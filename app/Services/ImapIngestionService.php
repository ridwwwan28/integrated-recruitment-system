<?php

namespace App\Services;

use App\Jobs\ParseAndScoreCvJob;
use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\EmailIngestionLogs;
use App\Models\JobVacancies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Webklex\IMAP\Facades\Client;
use Webklex\PHPIMAP\Message;
use ZipArchive;

class ImapIngestionService
{
    /**
     * Connect to IMAP, fetch unread recruitment emails, and ingest applications.
     *
     * @return array{total_checked: int, created_count: int, skipped_count: int, failed_count: int}
     */
    public function fetchAndIngest(int $limit = 50, bool $onlyUnseen = true, bool $dryRun = false): array
    {
        $stats = [
            'total_checked' => 0,
            'created_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
        ];

        try {
            $client = Client::account(config('imap.default', 'default'));
            $client->connect();

            $inbox = $client->getFolder('INBOX');
            $query = $inbox->query();

            if ($onlyUnseen) {
                $query->whereUnseen();
            } else {
                $query->whereAll();
            }

            if ($limit > 0) {
                $query->limit($limit);
            }

            $messages = $query->get();
            $stats['total_checked'] = count($messages);

            foreach ($messages as $message) {
                $this->processMessage($message, $stats, $dryRun);
            }

            $client->disconnect();
        } catch (\Throwable $e) {
            Log::error('ImapIngestionService: Connection or fetching error: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            $stats['failed_count']++;
        }

        return $stats;
    }

    /**
     * Process a single IMAP message.
     *
     * @param  array{total_checked: int, created_count: int, skipped_count: int, failed_count: int}  $stats
     */
    public function processMessage(Message $message, array &$stats, bool $dryRun = false): void
    {
        $messageId = $this->resolveMessageId($message);
        $subject = (string) $message->getSubject();
        $senderList = $message->getFrom();
        $sender = ! empty($senderList) ? ($senderList[0]->mail ?? '') : '';

        // 1. Idempotency check: if this message was already successfully processed, skip
        $existingLog = EmailIngestionLogs::where('message_id', $messageId)->first();
        if ($existingLog && $existingLog->status === 'success') {
            if (! $dryRun) {
                $message->setFlag(['Seen']);
            }
            $stats['skipped_count']++;

            return;
        }

        // 2. Parse candidate details from email
        $candidateData = $this->parseEmailMessage($message);
        if (empty($candidateData['candidate_email'])) {
            if (! $dryRun) {
                EmailIngestionLogs::updateOrCreate(
                    ['message_id' => $messageId],
                    [
                        'message_uid' => $message->getUid(),
                        'sender' => $sender,
                        'subject' => $subject,
                        'status' => 'skipped',
                        'reason' => 'Could not determine a valid candidate email address.',
                    ]
                );
                $message->setFlag(['Seen']);
            }
            $stats['skipped_count']++;

            return;
        }

        // 3. Extract CV attachment (if present)
        $cvAttachment = $this->extractCvAttachment($message);

        // Check if this is a legitimate recruitment application
        $isRecruitment = $candidateData['source'] === 'Email / Jobstreet'
            || $cvAttachment !== null
            || preg_match('/(?:lamaran|melamar|apply|recruitment|rekrutmen|cv|curriculum\s+vitae|resume)\b/i', $subject);

        if (! $isRecruitment) {
            if (! $dryRun) {
                EmailIngestionLogs::updateOrCreate(
                    ['message_id' => $messageId],
                    [
                        'message_uid' => $message->getUid(),
                        'sender' => $sender,
                        'subject' => $subject,
                        'status' => 'skipped',
                        'reason' => 'Not a recruitment application email.',
                    ]
                );
                $message->setFlag(['Seen']);
            }
            $stats['skipped_count']++;

            return;
        }

        if ($dryRun) {
            $stats['created_count']++;

            return;
        }

        // 4. Ingest candidate and application within a transaction
        try {
            DB::transaction(function () use ($candidateData, $cvAttachment, $messageId, $message, $sender, $subject, &$stats) {
                $candidateName = trim((string) preg_replace('/\s+(melalui|via)\s+(SEEK|Jobstreet)/i', '', $candidateData['candidate_name']));
                if ($candidateName === '') {
                    $candidateName = 'New Candidate';
                }

                $candidate = Candidates::firstOrCreate(
                    ['email' => $candidateData['candidate_email']],
                    [
                        'name' => $candidateName,
                        'phone' => $candidateData['candidate_phone'] ?? '-',
                        'age' => 0,
                        'location' => '-',
                    ]
                );

                $jobVacancyId = $this->resolveJobVacancy($candidateData['job_title'] ?? null);

                $application = Applications::create([
                    'candidate_id' => $candidate->id,
                    'job_vacant_id' => $jobVacancyId > 0 ? $jobVacancyId : null,
                    'status' => 'applied',
                    'source' => $candidateData['source'] ?? 'Email / IMAP',
                ]);

                // Save CV attachment only if physical file is present
                if ($cvAttachment) {
                    $filename = Str::slug($candidate->name).'-'.time().'.'.$cvAttachment['extension'];
                    $filePath = 'cv/'.$filename;

                    Storage::disk('public')->put($filePath, $cvAttachment['content']);
                    Storage::disk('local')->put($filePath, $cvAttachment['content']);

                    CandidateDocuments::create([
                        'candidate_id' => $candidate->id,
                        'type' => 'cv',
                        'filename' => $cvAttachment['original_name'] ?: $filename,
                        'file_path' => $filePath,
                    ]);
                }

                // Record ingestion log for idempotency
                EmailIngestionLogs::updateOrCreate(
                    ['message_id' => $messageId],
                    [
                        'message_uid' => $message->getUid(),
                        'sender' => $sender,
                        'subject' => $subject,
                        'candidate_email' => $candidate->email,
                        'status' => 'success',
                        'reason' => null,
                        'application_id' => $application->id,
                    ]
                );

                // Dispatch automated CV scoring job (pass clean text if no file attachment)
                $rawCvText = ! $cvAttachment ? $this->extractCleanText($message) : null;
                ParseAndScoreCvJob::dispatch($application->id, $rawCvText);

                // Mark message as seen
                $message->setFlag(['Seen']);

                $stats['created_count']++;
            });
        } catch (\Throwable $e) {
            Log::error('ImapIngestionService: Failed to ingest application from message: '.$e->getMessage(), [
                'message_id' => $messageId,
                'subject' => $subject,
                'sender' => $sender,
            ]);

            EmailIngestionLogs::updateOrCreate(
                ['message_id' => $messageId],
                [
                    'message_uid' => $message->getUid(),
                    'sender' => $sender,
                    'subject' => $subject,
                    'candidate_email' => $candidateData['candidate_email'] ?? null,
                    'status' => 'failed',
                    'reason' => 'Ingestion error: '.$e->getMessage(),
                ]
            );

            $stats['failed_count']++;
        }
    }

    /**
     * Resolve a unique Message-ID from the message, falling back to UID and date.
     */
    public function resolveMessageId(Message $message): string
    {
        $rawMessageId = null;
        try {
            $msgIdAttr = $message->getMessageId();
            if ($msgIdAttr) {
                $rawMessageId = is_array($msgIdAttr) ? ($msgIdAttr[0] ?? null) : (string) $msgIdAttr;
            }
        } catch (\Throwable) {
            $rawMessageId = null;
        }

        if (! empty($rawMessageId)) {
            return trim((string) $rawMessageId, "<> \t\n\r\0\x0B");
        }

        $uid = $message->getUid();
        $date = $message->getDate();

        return 'uid-'.$uid.'-'.($date ? $date->format('YmdHis') : time());
    }

    /**
     * Parse candidate info (name, email, phone, job_title, source) from email body and headers.
     *
     * @return array{candidate_name: string, candidate_email: ?string, candidate_phone: ?string, job_title: ?string, source: string}
     */
    public function parseEmailMessage(Message $message): array
    {
        $text = $this->extractCleanText($message);
        $subject = (string) $message->getSubject();

        $senderList = $message->getFrom();
        $fromObj = ! empty($senderList) ? $senderList[0] : null;
        $fromEmail = $fromObj?->mail ?? '';
        $fromName = $fromObj?->personal ?? '';

        $isSeekOrJobstreet = str_contains(strtolower($fromEmail), 'seek.com')
            || str_contains(strtolower($fromEmail), 'jobstreet.com')
            || str_contains(strtolower($subject), 'seek')
            || str_contains(strtolower($subject), 'jobstreet')
            || preg_match('/(?:melalui|via)\s+(?:SEEK|Jobstreet)/i', $fromName)
            || preg_match('/(?:melalui|via)\s+(?:SEEK|Jobstreet)/i', $subject);

        $candidateName = '';
        $candidateEmail = null;
        $candidatePhone = null;
        $jobTitle = null;
        $source = $isSeekOrJobstreet ? 'Email / Jobstreet' : 'Email / Direct';

        if ($isSeekOrJobstreet) {
            // 1. Ekstrak Nama Kandidat
            if (preg_match('/Nama\s*\n\s*([^\n\(\<]+)/i', $text, $nameMatch)) {
                $candidateName = trim($nameMatch[1]);
            } elseif (! empty($fromName)) {
                $candidateName = trim((string) preg_replace('/\s+(melalui|via)\s+(SEEK|Jobstreet)/i', '', $fromName));
            }

            // 2. Ekstrak Email Asli Kandidat dari Isi Email
            if (preg_match('/Email\s*\n\s*([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i', $text, $emailMatch)) {
                $candidateEmail = trim($emailMatch[1]);
            } else {
                if (preg_match('/([a-zA-Z0-9._%+-]+@(?!employer\.seek\.com|seek\.com|jobstreet\.com)[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i', $text, $anyEmail)) {
                    $candidateEmail = trim($anyEmail[1]);
                }
            }

            // 3. Ekstrak Nomor Telepon
            if (preg_match('/(?:Telepon|Nomor\s*HP|No\.?\s*Telp|Phone)[:\s]*\n?\s*([\+0-9\s\-]{8,25})/i', $text, $phoneMatch)) {
                $candidatePhone = trim($phoneMatch[1]);
            }

            // 4. Ekstrak Posisi Lowongan
            if (preg_match('/(?:melamar\s+untuk\s+posisi|untuk\s+posisi|posisi\s+lowongan|posisi)[:\s]+([^\n\(\<]+)/i', $text, $posMatch)) {
                $jobTitle = trim($posMatch[1]);
            } elseif (preg_match('/(?:posisi|untuk|lamaran|apply for)\s+([^-\(\n]+)/i', $subject, $subjMatch)) {
                $jobTitle = trim($subjMatch[1]);
            }
        } else {
            // Direct candidate email application
            $candidateName = ! empty($fromName) ? trim($fromName) : (! empty($fromEmail) ? explode('@', $fromEmail)[0] : 'New Candidate');
            $candidateEmail = ! empty($fromEmail) ? trim($fromEmail) : null;

            // Ekstrak telepon jika ada di body
            if (preg_match('/(?:Telepon|Nomor\s*HP|No\.?\s*Telp|Phone|WA|WhatsApp)[:\s]*([+0-9\s\-]{8,25})/i', $text, $phoneMatch)) {
                $candidatePhone = trim($phoneMatch[1]);
            }

            // Ekstrak posisi dari Subject (misal: "Lamaran Pekerjaan: Graphic Designer - John Doe")
            if (preg_match('/(?:lamaran\s+(?:pekerjaan|kerja)?|apply\s+for|posisi)[:\s\-]+([^-\(\n]+)/i', $subject, $subjMatch)) {
                $jobTitle = trim($subjMatch[1]);
            } elseif (preg_match('/[-–—]\s*([^-\(\n]+)$/u', $subject, $subjEndMatch)) {
                $jobTitle = trim($subjEndMatch[1]);
            }
        }

        // Clean job title if extracted
        if ($jobTitle !== null) {
            $jobTitle = trim(preg_replace('/\s+(?:di\s+PT|at\s+|di\s+).*$/i', '', $jobTitle));
            $jobTitle = trim($jobTitle, " \t\n\r\0\x0B.,:;!?-");
        }

        return [
            'candidate_name' => $candidateName ?: 'New Candidate',
            'candidate_email' => $candidateEmail,
            'candidate_phone' => $candidatePhone,
            'job_title' => $jobTitle,
            'source' => $source,
        ];
    }

    /**
     * Extract and normalize plain text from message body (supporting HTML conversion).
     */
    public function extractCleanText(Message $message): string
    {
        $text = '';
        try {
            if ($message->hasTextBody()) {
                $text = (string) $message->getTextBody();
            }
        } catch (\Throwable) {
            $text = '';
        }

        if (empty(trim($text))) {
            try {
                if ($message->hasHTMLBody()) {
                    $html = (string) $message->getHTMLBody();
                    $html = (string) preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $html);
                    $html = (string) preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html);
                    $text = (string) preg_replace('/<br\s*\/?>/i', "\n", $html);
                    $text = (string) preg_replace('/<\/(p|div|tr|li|h[1-6]|table|td)>/i', "\n", $text);
                    $text = strip_tags($text);
                    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $text = (string) preg_replace("/[ \t]+/", ' ', $text);
                }
            } catch (\Throwable) {
                $text = '';
            }
        }

        return (string) preg_replace("/\r\n|\r/", "\n", $text);
    }

    /**
     * Match candidate job title against JobVacancies records.
     * Matches exact, substring, and normalized alphanumeric strings.
     * Returns vacancy ID on match, or 0 if not found.
     */
    public function resolveJobVacancy(?string $rawTitle): int
    {
        if (empty($rawTitle)) {
            return 0;
        }

        $cleanTitle = trim($rawTitle);

        // 1. Direct search (substring / exact)
        $matched = JobVacancies::where('title', 'like', '%'.$cleanTitle.'%')->first();

        // 2. Flexible search (alphanumeric only, lowercase comparison)
        if (! $matched) {
            $cleanSearch = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $cleanTitle));
            if (! empty($cleanSearch)) {
                $matched = JobVacancies::all()->first(function ($vacancy) use ($cleanSearch) {
                    $cleanDbTitle = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $vacancy->title));

                    return str_contains($cleanSearch, $cleanDbTitle) || str_contains($cleanDbTitle, $cleanSearch);
                });
            }
        }

        return $matched ? $matched->id : 0;
    }

    /**
     * Extract primary CV document attachment from message.
     * Prioritizes PDF, then DOCX/DOC, and automatically unpacks ZIP archives.
     *
     * @return array{content: string, extension: string, original_name: string}|null
     */
    public function extractCvAttachment(Message $message): ?array
    {
        try {
            $attachments = $message->getAttachments();
        } catch (\Throwable) {
            return null;
        }

        if ($attachments->isEmpty()) {
            return null;
        }

        $pdfCandidate = null;
        $docCandidate = null;
        $zipCandidate = null;

        foreach ($attachments as $att) {
            $name = $att->getName() ?: 'document';
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: ($att->getExtension() ?? ''));

            if ($ext === 'pdf') {
                $pdfCandidate = [
                    'content' => $att->getContent(),
                    'extension' => 'pdf',
                    'original_name' => $name,
                ];
                break; // Top priority
            }

            if (in_array($ext, ['docx', 'doc']) && ! $docCandidate) {
                $docCandidate = [
                    'content' => $att->getContent(),
                    'extension' => $ext,
                    'original_name' => $name,
                ];
            }

            if ($ext === 'zip' && ! $zipCandidate) {
                $zipCandidate = [
                    'content' => $att->getContent(),
                    'extension' => 'zip',
                    'original_name' => $name,
                ];
            }
        }

        if ($pdfCandidate) {
            return $pdfCandidate;
        }

        if ($docCandidate) {
            return $docCandidate;
        }

        if ($zipCandidate && class_exists(ZipArchive::class)) {
            return $this->resolveZipAttachment($zipCandidate['content']);
        }

        return null;
    }

    /**
     * Unpack ZIP archive to find and extract primary PDF or DOCX file.
     *
     * @return array{content: string, extension: string, original_name: string}|null
     */
    public function resolveZipAttachment(string $rawContent): ?array
    {
        $tempZipPath = tempnam(sys_get_temp_dir(), 'imap_zip_');
        file_put_contents($tempZipPath, $rawContent);

        $zip = new ZipArchive;
        if ($zip->open($tempZipPath) === true) {
            $pdfIndex = -1;
            $docIndex = -1;
            $bestName = null;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'] ?? '';

                if (str_ends_with($name, '/') || str_contains($name, '__MACOSX') || str_starts_with(basename($name), '.')) {
                    continue;
                }

                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

                if ($ext === 'pdf') {
                    $pdfIndex = $i;
                    $bestName = basename($name);
                    break;
                }

                if (in_array($ext, ['docx', 'doc']) && $docIndex === -1) {
                    $docIndex = $i;
                    $bestName = basename($name);
                }
            }

            $chosenIndex = $pdfIndex !== -1 ? $pdfIndex : $docIndex;

            if ($chosenIndex !== -1) {
                $extractedContent = $zip->getFromIndex($chosenIndex);
                $chosenExt = strtolower(pathinfo($bestName, PATHINFO_EXTENSION));
                $zip->close();
                @unlink($tempZipPath);

                if ($extractedContent !== false && ! empty($extractedContent)) {
                    return [
                        'content' => $extractedContent,
                        'extension' => $chosenExt,
                        'original_name' => $bestName,
                    ];
                }
            } else {
                $zip->close();
            }
        }

        @unlink($tempZipPath);

        return null;
    }
}
