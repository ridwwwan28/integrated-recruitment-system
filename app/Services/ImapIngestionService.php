<?php

namespace App\Services;

use App\Jobs\ParseAndScoreCvJob;
use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\EmailIngestionLogs;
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
     * Menghubungkan ke server IMAP, mengambil email lamaran yang belum dibaca dari satu atau beberapa folder, dan memproses data lamaran kandidat.
     *
     * @param  string|array<int, string>|null  $folderNames
     * @return array{total_checked: int, created_count: int, skipped_count: int, failed_count: int, folders_checked: array<string, int>}
     */
    public function fetchAndIngest(
        int $limit = 50,
        bool $onlyUnseen = true,
        bool $dryRun = false,
        ?string $accountName = null,
        string|array|null $folderNames = null
    ): array {
        $stats = [
            'total_checked' => 0,
            'created_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
            'folders_checked' => [],
        ];

        $targetAccount = $accountName ?: config('imap.default', 'recruitment');

        if ($folderNames === null) {
            $rawFolders = config("imap.accounts.{$targetAccount}.folders")
                ?? config("imap.accounts.{$targetAccount}.folder", 'INBOX');
            $targetFolders = is_array($rawFolders) ? $rawFolders : explode(',', (string) $rawFolders);
        } else {
            $targetFolders = is_array($folderNames) ? $folderNames : explode(',', $folderNames);
        }

        $targetFolders = array_values(array_filter(array_map('trim', $targetFolders)));
        if (empty($targetFolders)) {
            $targetFolders = ['INBOX'];
        }

        try {
            $client = Client::account($targetAccount);
            $client->connect();

            foreach ($targetFolders as $folderName) {
                try {
                    $folder = $client->getFolder($folderName);
                    if (! $folder) {
                        Log::warning("ImapIngestionService: Folder '{$folderName}' not found on account '{$targetAccount}'.");

                        continue;
                    }

                    $chunkSize = 10;
                    $targetLimit = $limit > 0 ? $limit : PHP_INT_MAX;

                    $query = $folder->query();
                    if ($onlyUnseen) {
                        $query->whereUnseen();
                    } else {
                        $query->whereAll();
                    }

                    // Ambil daftar integer UID pesan dari server IMAP secara ringan (tanpa download body)
                    $availableUids = $query->search();
                    $totalFound = $availableUids->count();

                    if ($totalFound === 0) {
                        $stats['folders_checked'][$folderName] = 0;

                        continue;
                    }

                    // Saring UID yang sudah pernah dicatat di database untuk akun dan folder ini
                    $alreadyProcessedUids = EmailIngestionLogs::query()
                        ->where(function ($q) use ($targetAccount, $folderName) {
                            $q->where(function ($sub) use ($targetAccount, $folderName) {
                                $sub->where('account', $targetAccount)
                                    ->where('folder', $folderName);
                            })->orWhere(function ($sub) {
                                $sub->whereNull('account')
                                    ->whereNull('folder');
                            });
                        })
                        ->whereIn('message_uid', $availableUids->all())
                        ->pluck('message_uid')
                        ->map(fn ($uid) => (int) $uid)
                        ->all();

                    $alreadyProcessedLookup = array_flip($alreadyProcessedUids);

                    // Hanya proses UID yang belum ada di database
                    $pendingUids = $availableUids->filter(function ($uid) use ($alreadyProcessedLookup) {
                        return ! isset($alreadyProcessedLookup[(int) $uid]);
                    })->values();

                    if ($targetLimit < PHP_INT_MAX) {
                        $pendingUids = $pendingUids->take($targetLimit);
                    }

                    $stats['total_checked'] += $pendingUids->count();
                    $stats['folders_checked'][$folderName] = ($stats['folders_checked'][$folderName] ?? 0) + $pendingUids->count();

                    if ($pendingUids->isEmpty()) {
                        continue;
                    }

                    // Ambil pesan-pesan baru secara bertahap (chunk 10) menggunakan whereUidIn
                    foreach ($pendingUids->chunk($chunkSize) as $uidChunk) {
                        $chunkQuery = $folder->query()->whereUidIn($uidChunk->all());
                        $messages = $chunkQuery->get();

                        foreach ($messages as $message) {
                            $this->processMessage($message, $stats, $dryRun, $targetAccount, $folderName);
                            gc_collect_cycles();
                        }

                        unset($messages);
                        gc_collect_cycles();
                    }
                } catch (\Throwable $folderException) {
                    Log::error("ImapIngestionService: Error processing folder '{$folderName}' on account '{$targetAccount}': ".$folderException->getMessage(), [
                        'account' => $targetAccount,
                        'folder' => $folderName,
                        'trace' => $folderException->getTraceAsString(),
                    ]);
                    $stats['failed_count']++;
                }
            }

            $client->disconnect();
        } catch (\Throwable $e) {
            Log::error('ImapIngestionService: Connection error: '.$e->getMessage(), [
                'account' => $targetAccount,
                'folders' => $targetFolders,
                'trace' => $e->getTraceAsString(),
            ]);
            $stats['failed_count']++;
        }

        return $stats;
    }

    /**
     * Menandai pesan sebagai sudah dibaca (Seen) hanya jika konfigurasi mark_as_seen diaktifkan.
     */
    public function markAsSeenIfConfigured(Message $message): void
    {
        if (config('imap.options.mark_as_seen', false)) {
            try {
                $message->setFlag(['Seen']);
            } catch (\Throwable $e) {
                Log::warning('ImapIngestionService: Gagal menyetel flag Seen pada email: '.$e->getMessage());
            }
        }
    }

    /**
     * Memproses satu pesan email IMAP menjadi data pelamar dan berkas CV.
     *
     * @param  array{total_checked: int, created_count: int, skipped_count: int, failed_count: int}  $stats
     */
    public function processMessage(Message $message, array &$stats, bool $dryRun = false, ?string $account = null, ?string $folderName = null): void
    {
        $messageId = $this->resolveMessageId($message);
        $subject = $this->decodeMimeSubject((string) $message->getSubject());
        $senderList = $message->getFrom();
        $sender = ! empty($senderList) ? ($senderList[0]->mail ?? '') : '';

        // Pemeriksaan idempoten: lewati jika pesan ini sudah berhasil diproses sebelumnya atau sudah memiliki lamaran terkait
        $existingLog = EmailIngestionLogs::where('message_id', $messageId)->first();
        if ($existingLog && ($existingLog->status === 'success' || $existingLog->application_id !== null)) {
            if (! $dryRun) {
                $this->markAsSeenIfConfigured($message);
            }
            $stats['skipped_count']++;

            return;
        }

        // Ekstrak data kandidat dari isi dan header email
        $candidateData = $this->parseEmailMessage($message);
        if (empty($candidateData['candidate_email'])) {
            if (! $dryRun) {
                EmailIngestionLogs::updateOrCreate(
                    ['message_id' => $messageId],
                    [
                        'message_uid' => $message->getUid(),
                        'account' => $account,
                        'folder' => $folderName,
                        'sender' => $sender,
                        'subject' => $subject,
                        'status' => 'skipped',
                        'reason' => 'Could not determine a valid candidate email address.',
                    ]
                );
                $this->markAsSeenIfConfigured($message);
            }
            $stats['skipped_count']++;

            return;
        }

        // Abaikan pengajuan formulir website tanpa posisi spesifik atau dengan posisi placeholder (misal: NONE, N/A, -)
        if ($candidateData['source'] === 'Website') {
            $rawPosition = trim((string) ($candidateData['job_title'] ?? ''));
            $isInvalidPosition = $rawPosition === ''
                || (bool) preg_match('/^(?:none|n\/?a|-+|tidak\s*ada|belum\s*ada)$/i', $rawPosition);

            if ($isInvalidPosition) {
                if (! $dryRun) {
                    EmailIngestionLogs::updateOrCreate(
                        ['message_id' => $messageId],
                        [
                            'message_uid' => $message->getUid(),
                            'account' => $account,
                            'folder' => $folderName,
                            'sender' => $sender,
                            'subject' => $subject,
                            'candidate_email' => $candidateData['candidate_email'],
                            'status' => 'skipped',
                            'reason' => 'Website submission skipped: Position is invalid or empty ('.($rawPosition ?: 'empty').').',
                        ]
                    );
                    $this->markAsSeenIfConfigured($message);
                }
                $stats['skipped_count']++;

                return;
            }
        }

        // Ekstrak berkas lampiran CV (jika ada)
        $cvAttachment = $this->extractCvAttachment($message);
        $cleanBodyText = $this->extractCleanText($message);

        // Tolak email internal Danpac, balasan thread HR, operasional karyawan, undangan/vendor, dan pengirim otomatis non-portal
        $nonApplicantReason = $this->detectNonApplicantReason(
            $sender,
            $subject,
            $cleanBodyText,
            $candidateData['source'],
            $cvAttachment
        );

        if ($nonApplicantReason !== null) {
            if (! $dryRun) {
                EmailIngestionLogs::updateOrCreate(
                    ['message_id' => $messageId],
                    [
                        'message_uid' => $message->getUid(),
                        'account' => $account,
                        'folder' => $folderName,
                        'sender' => $sender,
                        'subject' => $subject,
                        'candidate_email' => $candidateData['candidate_email'],
                        'status' => 'skipped',
                        'reason' => $nonApplicantReason,
                    ]
                );
                $this->markAsSeenIfConfigured($message);
            }
            $stats['skipped_count']++;

            return;
        }

        // Tolak seluruh email tanpa lampiran berkas CV yang valid (PDF, DOC, DOCX, atau ZIP berisi PDF/DOC/DOCX)
        if ($cvAttachment === null) {
            if (! $dryRun) {
                EmailIngestionLogs::updateOrCreate(
                    ['message_id' => $messageId],
                    [
                        'message_uid' => $message->getUid(),
                        'account' => $account,
                        'folder' => $folderName,
                        'sender' => $sender,
                        'subject' => $subject,
                        'candidate_email' => $candidateData['candidate_email'],
                        'status' => 'skipped',
                        'reason' => 'Not a recruitment application email (no valid CV attachment).',
                    ]
                );
                $this->markAsSeenIfConfigured($message);
            }
            $stats['skipped_count']++;

            return;
        }

        if ($dryRun) {
            $stats['created_count']++;

            return;
        }

        // Simpan data kandidat dan lamaran dalam database transaction
        $application = null;
        $rawCvText = null;

        try {
            DB::transaction(function () use ($candidateData, $cvAttachment, $messageId, $message, $sender, $subject, $account, $folderName, &$stats, &$application, &$rawCvText) {
                $candidateName = $this->sanitizeCandidateName((string) preg_replace('/\s+(melalui|via)\s+(SEEK|Jobstreet|LinkedIn|Glints)/i', '', $candidateData['candidate_name']));
                if ($candidateName === '') {
                    $candidateName = 'New Candidate';
                }

                $candidate = app(CandidateResolutionService::class)->findOrCreateCandidate([
                    'name' => $candidateName,
                    'email' => $candidateData['candidate_email'],
                    'phone' => $candidateData['candidate_phone'] ?? '-',
                    'age' => 0,
                    'location' => '-',
                ]);

                $jobVacancyId = $this->resolveJobVacancy($candidateData['job_title'] ?? null);

                $application = Applications::create([
                    'candidate_id' => $candidate->id,
                    'job_vacant_id' => $jobVacancyId > 0 ? $jobVacancyId : null,
                    'status' => 'applied',
                    'source' => $candidateData['source'] ?? 'Email',
                ]);

                // Simpan berkas fisik CV hanya jika belum ada dokumen dengan nama berkas asli yang sama
                if ($cvAttachment) {
                    $originalName = $cvAttachment['original_name'] ?: (Str::slug($candidate->name).'-'.time().'.'.$cvAttachment['extension']);
                    $alreadyStored = ! empty($cvAttachment['original_name'])
                        && CandidateDocuments::where('candidate_id', $candidate->id)
                            ->whereIn('type', ['cv', 'CV'])
                            ->where('filename', $cvAttachment['original_name'])
                            ->exists();

                    if (! $alreadyStored) {
                        $filename = Str::slug($candidate->name).'-'.time().'.'.$cvAttachment['extension'];
                        $filePath = 'cv/'.$filename;

                        Storage::disk('public')->put($filePath, $cvAttachment['content']);
                        Storage::disk('local')->put($filePath, $cvAttachment['content']);

                        CandidateDocuments::create([
                            'candidate_id' => $candidate->id,
                            'type' => 'cv',
                            'filename' => $originalName,
                            'file_path' => $filePath,
                        ]);
                    }
                }

                // Catat riwayat log penarikan email untuk menjaga idempotensi
                try {
                    EmailIngestionLogs::updateOrCreate(
                        ['message_id' => $messageId],
                        [
                            'message_uid' => $message->getUid(),
                            'account' => $account,
                            'folder' => $folderName,
                            'sender' => $sender,
                            'subject' => $subject,
                            'candidate_email' => $candidate->email,
                            'status' => 'success',
                            'reason' => null,
                            'application_id' => $application->id,
                        ]
                    );
                } catch (\Throwable) {
                    EmailIngestionLogs::where('message_id', $messageId)->update([
                        'message_uid' => $message->getUid(),
                        'account' => $account,
                        'folder' => $folderName,
                        'sender' => $sender,
                        'subject' => $subject,
                        'candidate_email' => $candidate->email,
                        'status' => 'success',
                        'reason' => null,
                        'application_id' => $application->id,
                    ]);
                }

                // Tandai pesan email sebagai sudah dibaca (Seen) hanya jika dikonfigurasi
                $this->markAsSeenIfConfigured($message);

                $rawCvText = ! $cvAttachment ? $this->extractCleanText($message) : null;
                $stats['created_count']++;
            });
        } catch (\Throwable $e) {
            Log::error('ImapIngestionService: Failed to ingest application from message: '.$e->getMessage(), [
                'message_id' => $messageId,
                'subject' => $subject,
                'sender' => $sender,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            EmailIngestionLogs::updateOrCreate(
                ['message_id' => $messageId],
                [
                    'message_uid' => $message->getUid(),
                    'account' => $account,
                    'folder' => $folderName,
                    'sender' => $sender,
                    'subject' => $subject,
                    'candidate_email' => $candidateData['candidate_email'] ?? null,
                    'status' => 'failed',
                    'reason' => 'Ingestion error: '.$e->getMessage(),
                ]
            );

            if (! $dryRun) {
                $this->markAsSeenIfConfigured($message);
            }

            $stats['failed_count']++;

            return;
        }

        // Picu job scoring dan parsing CV di luar transaksi agar kegagalan parsing tidak membatalkan penyimpanan lamaran
        if ($application) {
            try {
                ParseAndScoreCvJob::dispatch($application->id, $rawCvText);
            } catch (\Throwable $e) {
                Log::warning('ImapIngestionService: Gagal menjalankan ParseAndScoreCvJob untuk lamaran #'.$application->id.': '.$e->getMessage(), [
                    'application_id' => $application->id,
                    'message_id' => $messageId,
                ]);
            }
        }
    }

    /**
     * Mendapatkan Message-ID unik dari pesan email, dengan fallback ke UID dan tanggal.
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
     * Membersihkan nama kandidat dari tanda kutip pembungkus, garis miring, dan karakter spasi berlebih.
     * Karakter petik tunggal di dalam nama tetap dipertahankan.
     */
    public function sanitizeCandidateName(?string $name): string
    {
        if (empty($name)) {
            return '';
        }

        $name = stripslashes($name);
        $name = (string) preg_replace('/^[\s"\'“”‘’`]+|[\s"\'“”‘’`]+$/u', '', $name);

        return trim($name);
    }

    /**
     * Mendeteksi alasan penolakan apabila email bukan merupakan lamaran kerja dari pelamar
     * (misal: email internal perusahaan, balasan thread HR, administrasi karyawan, undangan/vendor, atau sistem otomatis).
     *
     * @param  array{content: string, extension: string, original_name: string}|null  $cvAttachment
     */
    public function detectNonApplicantReason(
        string $fromEmail,
        string $subject,
        string $bodyText,
        string $source,
        ?array $cvAttachment = null
    ): ?string {
        $fromLower = strtolower(trim($fromEmail));

        // 1. Tolak email internal karyawan Danpac Pharma maupun akun IMAP sistem sendiri
        if ($fromLower !== '' && (str_contains($fromLower, '@danpacpharma.com') || str_contains($fromLower, '@danpac-pharma.com'))) {
            return 'Not a recruitment application email (internal Danpac Pharma sender).';
        }

        $configuredImapUsernames = collect(config('imap.accounts', []))
            ->pluck('username')
            ->filter()
            ->map(fn ($username) => strtolower(trim((string) $username)))
            ->all();

        if ($fromLower !== '' && in_array($fromLower, $configuredImapUsernames, true)) {
            return 'Not a recruitment application email (own system IMAP sender).';
        }

        // 2. Untuk sumber Email langsung, terapkan penyaringan ketat terhadap email non-pelamar
        if ($source === 'Email') {
            if (preg_match('/^(?:noreply|no-reply|donotreply|do-not-reply|mailer-daemon|postmaster|notifications?|newsletter|billing|bounce)@/i', $fromLower)) {
                return 'Not a recruitment application email (automated or system sender).';
            }

            if (preg_match('/^\s*(?:re|fw|fwd)\s*:/i', $subject)) {
                return 'Not a recruitment application email (reply or forward thread).';
            }

            $nonApplicantSubjectPattern = '/\b(?:seragam|absensi|lembur|cuti|payroll|umut|hris|talenta|allemployee|perubahan\s+status(?:\s+karyawan)?|welcoming\s+letter|spkwt|pkwt|kontrak\s+kerja|psikotest|kelengkapan\s+dokumen|offering\s+letter|mutasi|resign|onboarding|mcu|medical\s+check\s*up|kerja\s*sama|kerjasama|partnership|penawaran|proposal|quotation|invoice|tagihan|faktur|meeting\s+invitations?|undangan|headhunter|outsourcing|newsletter|verifikasi|otp)\b/i';

            if (preg_match($nonApplicantSubjectPattern, $subject)) {
                return 'Not a recruitment application email (HR operational, follow-up, or vendor/invitation subject).';
            }

            if ($cvAttachment !== null && ! empty($cvAttachment['original_name'])) {
                $nonCvAttachmentPattern = '/\b(?:seragam|absensi|payroll|spkwt|pkwt|kontrak|welcoming|offering|proposal|invoice|tagihan|faktur|quotation|undangan|psikotest)\b/i';
                if (preg_match($nonCvAttachmentPattern, (string) $cvAttachment['original_name'])) {
                    return 'Not a recruitment application email (non-CV attachment filename).';
                }
            }
        }

        return null;
    }

    /**
     * Mendeteksi sumber rekrutmen (Website, Jobstreet, LinkedIn, Glints, Email) berdasarkan alamat pengirim dan subjek email.
     */
    public function resolveEmailSource(string $fromEmail, string $fromName, string $subject): string
    {
        $fromLower = strtolower($fromEmail);
        $subjectLower = strtolower($subject);
        $headerContext = strtolower($fromName.' '.$subject);

        if (str_contains($fromLower, 'danpac.co.id')
            || str_contains($subjectLower, 'career submission')
            || str_contains($subjectLower, 'career application')) {
            return 'Website';
        }

        if (str_contains($fromLower, 'seek.com')
            || str_contains($fromLower, 'jobstreet.com')
            || str_contains($subjectLower, 'jobstreet')
            || str_contains($subjectLower, 'seek')
            || preg_match('/(?:melalui|via)\s+(?:SEEK|Jobstreet)/i', $headerContext)) {
            return 'Jobstreet';
        }

        if (str_contains($fromLower, 'linkedin.com')
            || str_contains($subjectLower, 'linkedin')
            || preg_match('/(?:melalui|via)\s+LinkedIn/i', $headerContext)) {
            return 'LinkedIn';
        }

        if (str_contains($fromLower, 'glints.com')
            || str_contains($subjectLower, 'glints')
            || preg_match('/(?:melalui|via)\s+Glints/i', $headerContext)) {
            return 'Glints';
        }

        return 'Email';
    }

    /**
     * Mengekstrak informasi kandidat (nama, email, telepon, posisi, sumber) dari isi dan header email.
     *
     * @return array{candidate_name: string, candidate_email: ?string, candidate_phone: ?string, job_title: ?string, source: string}
     */
    public function parseEmailMessage(Message $message): array
    {
        $text = $this->extractCleanText($message);
        $subject = $this->decodeMimeSubject((string) $message->getSubject());

        $senderList = $message->getFrom();
        $fromObj = ! empty($senderList) ? $senderList[0] : null;
        $fromEmail = $fromObj?->mail ?? '';
        $fromName = $this->sanitizeCandidateName($fromObj?->personal ?? '');

        $source = $this->resolveEmailSource($fromEmail, $fromName, $subject);

        $candidateName = '';
        $candidateEmail = null;
        $candidatePhone = null;
        $jobTitle = null;

        if ($source === 'Website') {
            if (preg_match('/(?:Nama(?:\s*Lengkap)?|Full\s*Name|Name)[:\s\n]+([^\n\(\<]+)/i', $text, $nameMatch)) {
                $candidateName = $this->sanitizeCandidateName($nameMatch[1]);
            } elseif (preg_match('/career\s+submission\s*-\s*[^-]+-\s*([^-\(\n]+)/i', $subject, $subjNameMatch)) {
                $candidateName = $this->sanitizeCandidateName($subjNameMatch[1]);
            }

            // Abaikan alamat internal/sistem Danpac agar email pengirim notifikasi tidak tersimpan sebagai email kandidat
            $isSystemEmail = static fn (string $email): bool => str_contains(strtolower($email), 'danpac.co.id')
                || str_contains(strtolower($email), 'danpacpharma.com');

            if (preg_match('/(?:Email(?:\s*Address)?|Alamat\s*Email)[:\s\n]+([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i', $text, $emailMatch)) {
                if (! $isSystemEmail($emailMatch[1])) {
                    $candidateEmail = trim($emailMatch[1]);
                }
            }

            if (! $candidateEmail && preg_match_all('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/i', $text, $allEmails)) {
                foreach ($allEmails[0] as $foundEmail) {
                    if (! $isSystemEmail($foundEmail)) {
                        $candidateEmail = trim($foundEmail);
                        break;
                    }
                }
            }

            if (preg_match('/(?:Telepon|No\.?\s*(?:HP|Telepon|Telp|WA)|Phone(?:\s*Number)?|Mobile|WhatsApp)[:\s\n]+([\+0-9\s\-]{8,25})/i', $text, $phoneMatch)) {
                $candidatePhone = trim($phoneMatch[1]);
            }

            if (preg_match('/(?:Posisi(?:\s*(?:yang\s*)?dilamar)?|Position(?:\s*Applied)?|Job(?:\s*Applied)?|Lowongan)[:\s\n]+([^\n\(\<]+)/i', $text, $posMatch)) {
                $jobTitle = trim($posMatch[1]);
            } elseif (preg_match('/career\s+submission[:\s\-]+([^-\(\n]+)/i', $subject, $subjMatch)) {
                $jobTitle = trim($subjMatch[1]);
            } elseif (preg_match('/(?:posisi|untuk|lamaran|apply for)\s+([^-\(\n]+)/i', $subject, $subjMatch)) {
                $jobTitle = trim($subjMatch[1]);
            }
        } elseif ($source === 'Jobstreet') {
            if (preg_match('/Nama\s*\n\s*([^\n\(\<]+)/i', $text, $nameMatch)) {
                $candidateName = $this->sanitizeCandidateName($nameMatch[1]);
            } elseif (! empty($fromName)) {
                $candidateName = $this->sanitizeCandidateName((string) preg_replace('/\s+(melalui|via)\s+(SEEK|Jobstreet)/i', '', $fromName));
            }

            if (preg_match('/Email\s*\n\s*([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i', $text, $emailMatch)) {
                $candidateEmail = trim($emailMatch[1]);
            } elseif (preg_match('/([a-zA-Z0-9._%+-]+@(?!employer\.seek\.com|seek\.com|jobstreet\.com)[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i', $text, $anyEmail)) {
                $candidateEmail = trim($anyEmail[1]);
            }

            if (preg_match('/(?:Telepon|Nomor\s*HP|No\.?\s*Telp|Phone)[:\s]*\n?\s*([\+0-9\s\-]{8,25})/i', $text, $phoneMatch)) {
                $candidatePhone = trim($phoneMatch[1]);
            }

            if (preg_match('/(?:melamar\s+untuk\s+posisi|untuk\s+posisi|posisi\s+lowongan|posisi)[:\s]+([^\n\(\<]+)/i', $text, $posMatch)) {
                $jobTitle = trim($posMatch[1]);
            } elseif (preg_match('/(?:posisi|untuk|lamaran|apply for)\s+([^\n\<]+)/i', $subject, $subjMatch)) {
                $extracted = $this->extractJobTitleAndCandidateNameFromSubject($subject);
                $jobTitle = $extracted['job_title'] ?? trim($subjMatch[1]);
            }
        } elseif ($source === 'LinkedIn' || $source === 'Glints') {
            if (preg_match('/(?:Nama(?:\s*Lengkap)?|Full\s*Name|Name)[:\s\n]+([^\n\(\<]+)/i', $text, $nameMatch)) {
                $candidateName = $this->sanitizeCandidateName($nameMatch[1]);
            } elseif (! empty($fromName)) {
                $candidateName = $this->sanitizeCandidateName((string) preg_replace('/\s+(melalui|via)\s+(LinkedIn|Glints)/i', '', $fromName));
            }

            $isPortalEmail = static fn (string $email): bool => (bool) preg_match('/@(linkedin\.com|glints\.com)/i', $email);

            if (! empty($fromEmail) && ! $isPortalEmail($fromEmail)) {
                $candidateEmail = trim($fromEmail);
            } elseif (preg_match('/(?:Email(?:\s*Address)?|Alamat\s*Email)[:\s\n]+([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i', $text, $emailMatch)) {
                $candidateEmail = trim($emailMatch[1]);
            } elseif (preg_match('/([a-zA-Z0-9._%+-]+@(?!linkedin\.com|glints\.com)[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i', $text, $anyEmail)) {
                $candidateEmail = trim($anyEmail[1]);
            }

            if (preg_match('/(?:Telepon|Nomor\s*HP|No\.?\s*Telp|Phone|WA|WhatsApp)[:\s\n]*([\+0-9\s\-]{8,25})/i', $text, $phoneMatch)) {
                $candidatePhone = trim($phoneMatch[1]);
            }

            if (preg_match('/(?:melamar\s+untuk\s+posisi|untuk\s+posisi|posisi\s+lowongan|posisi)[:\s]+([^\n\(\<]+)/i', $text, $posMatch)) {
                $jobTitle = trim($posMatch[1]);
            } elseif (preg_match('/(?:posisi|untuk|lamaran|apply for)\s+([^\n\<]+)/i', $subject, $subjMatch)) {
                $extracted = $this->extractJobTitleAndCandidateNameFromSubject($subject);
                $jobTitle = $extracted['job_title'] ?? trim($subjMatch[1]);
            }
        } else {
            $candidateName = ! empty($fromName) ? $this->sanitizeCandidateName($fromName) : (! empty($fromEmail) ? explode('@', $fromEmail)[0] : 'New Candidate');
            $candidateEmail = ! empty($fromEmail) ? trim($fromEmail) : null;

            if (preg_match('/(?:Telepon|Nomor\s*HP|No\.?\s*Telp|Phone|WA|WhatsApp)[:\s]*([+0-9\s\-]{8,25})/i', $text, $phoneMatch)) {
                $candidatePhone = trim($phoneMatch[1]);
            }

            $extracted = $this->extractJobTitleAndCandidateNameFromSubject($subject);
            $jobTitle = $extracted['job_title'];

            if (! empty($extracted['candidate_name'])) {
                $isDefaultName = empty($fromName)
                    || strtolower($fromName) === strtolower(explode('@', (string) $fromEmail)[0])
                    || in_array(strtolower($candidateName), ['new candidate', 'candidate'], true);

                if ($isDefaultName) {
                    $candidateName = $this->sanitizeCandidateName($extracted['candidate_name']);
                }
            }

            if ($jobTitle === null) {
                if (preg_match('/(?:Posisi(?:\s*(?:yang\s*)?dilamar)?|Position(?:\s*Applied)?|melamar\s+untuk\s+posisi|untuk\s+posisi|posisi\s+lowongan|posisi)[:\s\n]+([^\n\(\<]+)/i', $text, $bodyPosMatch)) {
                    $jobTitle = trim($bodyPosMatch[1]);
                }
            }
        }

        $candidateName = $this->sanitizeCandidateName((string) preg_replace('/\s+(melalui|via)\s+(SEEK|Jobstreet|LinkedIn|Glints)/i', '', $candidateName));

        // Pastikan nama awal dari header/isi email bukan jabatan, institusi, atau potongan frasa tidak valid
        if ($candidateName !== '' && ! CvParserService::isValidHumanCandidateName($candidateName)) {
            $candidateName = 'New Candidate';
        }

        if ($jobTitle !== null) {
            $jobTitle = trim(preg_replace('/\s+(?:di\s+PT|at\s+|di\s+).*$/i', '', $jobTitle));
            $jobTitle = trim($jobTitle, " \t\n\r\0\x0B.,:;!?-[]");
            if ($jobTitle === '') {
                $jobTitle = null;
            }
        }

        return [
            'candidate_name' => $this->sanitizeCandidateName($candidateName) ?: 'New Candidate',
            'candidate_email' => $candidateEmail !== null ? CvParserService::sanitizeCandidateEmail($candidateEmail) : null,
            'candidate_phone' => $candidatePhone,
            'job_title' => $jobTitle,
            'source' => $source,
        ];
    }

    /**
     * Mengekstrak judul posisi dan nama kandidat dari subjek email lamaran.
     * Mendukung format lamaran [posisi], lowongan [posisi], dan nama posisi lowongan langsung.
     *
     * @return array{job_title: ?string, candidate_name: ?string}
     */
    public function extractJobTitleAndCandidateNameFromSubject(string $subject): array
    {
        $decodedSubj = $this->decodeMimeSubject($subject);
        $cleanSubj = trim((string) preg_replace('/^(?:re|fwd|fw)\s*:\s*/i', '', trim($decodedSubj)));

        if ($cleanSubj === '') {
            return ['job_title' => null, 'candidate_name' => null];
        }

        $jobTitle = null;
        $candidateName = null;
        $resolver = app(JobVacancyResolutionService::class);

        // Normalisasi awalan jika berupa kurung pembungkus seperti [Lamaran ...] atau [Lowongan ...]
        $normalizedSubj = (string) preg_replace('/^\[\s*(?:lamaran|lowongan)(?:\s+(?:pekerjaan|kerja))?\s*\]\s*[:\-_]?\s*/i', 'Lamaran: ', $cleanSubj);

        // Pola dengan kata kunci: lamaran [posisi], lowongan [posisi], apply for [posisi], posisi [posisi]
        $keywordPattern = '/(?:lamaran(?:\s+(?:pekerjaan|kerja))?|lowongan(?:\s+(?:pekerjaan|kerja))?|apply\s+for|posisi)[:\s\-_]+(?:\[([^\]]+)\]|([^\n]+))/i';

        if (preg_match($keywordPattern, $normalizedSubj, $subjMatch)) {
            if (! empty($subjMatch[1])) {
                $jobTitle = trim($subjMatch[1]);

                // Ekstrak nama kandidat jika tertera setelah tanda strip atau garis bawah di subjek
                if (preg_match('/[-–—_]\s*([^-\[\]\n_]+)$/u', $cleanSubj, $nameMatch)) {
                    $trailing = trim($nameMatch[1]);
                    if (! empty($resolver->extractCities($trailing))) {
                        $jobTitle .= ' - '.$trailing;
                    } else {
                        $candidateName = $trailing;
                    }
                }
            } else {
                $rest = trim($subjMatch[2]);
                if (preg_match('/[-–—_]/u', $rest)) {
                    $parts = preg_split('/\s*(?:[-–—]+|_)\s*/u', $rest, -1, PREG_SPLIT_NO_EMPTY);
                    if (is_array($parts) && count($parts) === 2) {
                        $part0 = trim($parts[0]);
                        $part1 = trim($parts[1]);

                        // Pertahankan bagian kedua jika merupakan nama kota/area penempatan (misal "ME - Bandung" atau "Marketing Executive _Jakarta")
                        if (! empty($resolver->extractCities($part1))) {
                            $jobTitle = $rest;
                        } elseif ($resolver->resolve($part1) > 0 && $resolver->resolve($part0) === 0) {
                            $jobTitle = $part1;
                            $candidateName = $part0;
                        } else {
                            $jobTitle = $part0;
                            $candidateName = $part1;
                        }
                    } elseif (is_array($parts) && count($parts) > 2) {
                        $lastPart = trim((string) end($parts));
                        if (! empty($resolver->extractCities($lastPart))) {
                            $jobTitle = $rest;
                        } else {
                            $candidateName = $lastPart;
                            $jobTitle = trim(implode(' - ', array_slice($parts, 0, -1)));
                        }
                    } else {
                        $jobTitle = $rest;
                    }
                } else {
                    $jobTitle = $rest;
                }
            }
        } elseif (preg_match('/^\[([^\]]+)\](?:\s*[-–—]\s*([^-\(\[\]\n]+))?/u', $cleanSubj, $bracketMatch)) {
            // Pola kurung siku di awal: [Posisi] atau [Posisi] - Nama Kandidat
            $potentialTitle = trim($bracketMatch[1]);
            $potentialName = ! empty($bracketMatch[2]) ? trim($bracketMatch[2]) : null;

            // Validasi kecocokan dengan data lowongan untuk mencegah tag umum seperti [Allemployee] atau [Internal] terdeteksi sebagai posisi
            if ($this->resolveJobVacancy($potentialTitle) > 0) {
                $jobTitle = $potentialTitle;
                $candidateName = $potentialName;
            }
        } elseif (preg_match('/^([^-\(\[\n]+)\s*[-–—]\s*\[([^\]]+)\]/u', $cleanSubj, $revBracketMatch)) {
            // Pola Nama Kandidat - [Posisi]
            $potentialName = trim($revBracketMatch[1]);
            $potentialTitle = trim($revBracketMatch[2]);

            if ($this->resolveJobVacancy($potentialTitle) > 0) {
                $candidateName = $potentialName;
                $jobTitle = $potentialTitle;
            }
        } elseif (str_contains($cleanSubj, '-') || str_contains($cleanSubj, '–') || str_contains($cleanSubj, '—') || str_contains($cleanSubj, '_')) {
            // Pola dengan pemisah strip/garis bawah: "Posisi - Nama", "Nama - Posisi", atau "Posisi_Kota"
            $parts = preg_split('/\s*(?:[-–—]+|_)\s*/u', $cleanSubj, -1, PREG_SPLIT_NO_EMPTY);
            if (is_array($parts) && count($parts) === 2) {
                $part0 = trim($parts[0]);
                $part1 = trim($parts[1]);

                if (! empty($resolver->extractCities($part1))) {
                    $jobTitle = $cleanSubj;
                } elseif ($this->resolveJobVacancy($part0) > 0) {
                    $jobTitle = $part0;
                    $candidateName = $part1;
                } elseif ($this->resolveJobVacancy($part1) > 0) {
                    $jobTitle = $part1;
                    $candidateName = $part0;
                }
            } elseif (is_array($parts) && count($parts) > 2) {
                $tail = trim(implode(' - ', array_slice($parts, 1)));
                $head = trim(implode(' - ', array_slice($parts, 0, -1)));

                if ($this->resolveJobVacancy($tail) > 0) {
                    $jobTitle = $tail;
                    $candidateName = trim($parts[0]);
                } elseif ($this->resolveJobVacancy($head) > 0) {
                    $jobTitle = $head;
                    $candidateName = trim((string) end($parts));
                } elseif (preg_match('/[-–—]\s*([^-\(\n]+)$/u', $cleanSubj, $subjEndMatch)) {
                    $jobTitle = trim($subjEndMatch[1]);
                }
            } else {
                if (preg_match('/[-–—]\s*([^-\(\n]+)$/u', $cleanSubj, $subjEndMatch)) {
                    $jobTitle = trim($subjEndMatch[1]);
                }
            }
        } else {
            // Subjek tunggal: periksa apakah cocok langsung dengan judul lowongan di JobVacancies
            if ($this->resolveJobVacancy($cleanSubj) > 0) {
                $jobTitle = $cleanSubj;
            }
        }

        // Pembersihan format posisi jika ditemukan
        if ($jobTitle !== null) {
            $jobTitle = trim(preg_replace('/\s+(?:di\s+PT|at\s+|di\s+).*$/i', '', $jobTitle));
            $jobTitle = trim($jobTitle, " \t\n\r\0\x0B.,:;!?-[]");
            if ($jobTitle === '') {
                $jobTitle = null;
            }
        }

        // Validasi nama kandidat agar bukan kata kunci sistem atau ekstensi berkas
        if ($candidateName !== null) {
            $candidateName = $this->sanitizeCandidateName($candidateName);
            $candidateName = trim($candidateName, " \t\n\r\0\x0B.,:;!?-[]");
            if (strlen($candidateName) < 2 || preg_match('/^(?:cv|resume|pdf|docx?|application|lamaran|lowongan)$/i', $candidateName)) {
                $candidateName = null;
            }
        }

        return [
            'job_title' => $jobTitle,
            'candidate_name' => $candidateName,
        ];
    }

    /**
     * Mengekstrak dan menormalisasi teks polos dari isi email (mendukung konversi dari format HTML).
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
     * Mencocokkan judul posisi kandidat dengan data lowongan di tabel JobVacancies.
     * Mendukung pencarian eksak, substring, dan normalisasi alfanumerik.
     * Mengembalikan ID lowongan jika cocok, atau 0 jika tidak ditemukan.
     */
    public function resolveJobVacancy(?string $rawTitle): int
    {
        return app(JobVacancyResolutionService::class)->resolve($rawTitle);
    }

    /**
     * Mendekode header subjek email berformat MIME encoded-word (misal =?UTF-8?Q?...?=).
     */
    public function decodeMimeSubject(string $subject): string
    {
        if ($subject === '' || ! str_contains($subject, '=?')) {
            return $subject;
        }

        if (function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode($subject, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($decoded) && $decoded !== '') {
                return trim($decoded);
            }
        }

        if (function_exists('mb_decode_mimeheader')) {
            $decoded = mb_decode_mimeheader($subject);
            if (is_string($decoded) && $decoded !== '') {
                return trim($decoded);
            }
        }

        return $subject;
    }

    /**
     * Mengekstrak berkas CV utama dari lampiran email.
     * Memprioritaskan PDF, lalu DOCX/DOC, dan secara otomatis membongkar arsip ZIP.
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
                break; // Prioritas utama (PDF)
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
     * Mengekstrak arsip ZIP untuk menemukan dan mengambil berkas PDF atau DOCX di dalamnya.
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
