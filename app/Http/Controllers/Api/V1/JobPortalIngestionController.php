<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ParseAndScoreCvJob;
use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\JobVacancies;
use App\Services\CandidateResolutionService;
use App\Services\CvParserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class JobPortalIngestionController extends Controller
{
    public function store(Request $request)
    {
        $rawContent = $request->getContent();
        $input = $request->all();

        // 1. Ekstrak data jika Zapier membungkus form fields ke dalam string JSON 'data' (multipart mode)
        if (isset($input['data']) && is_string($input['data'])) {
            $decodedData = json_decode($input['data'], true);
            if (is_array($decodedData)) {
                $input = array_merge($input, $decodedData);
            }
        }

        // 2. Fallback jika Content-Type dari Zapier tidak terbaca sebagai JSON oleh Laravel
        if (empty($input) && ! empty($rawContent)) {
            $decoded = json_decode($rawContent, true);
            if (is_array($decoded)) {
                $input = $decoded;
            }
        }

        $aliases = [
            'name' => 'candidate_name',
            'email' => 'candidate_email',
            'phone' => 'candidate_phone',
        ];
        foreach ($aliases as $alias => $target) {
            if (! empty($input[$alias]) && empty($input[$target])) {
                $input[$target] = $input[$alias];
            }
        }

        // 4. Pencocokan lowongan: cari berdasarkan job_title atau validasi job_vacancy_id
        $resolvedVacancyId = 0;

        // A. Jika ada job_title, cocokkan ke database job_vacancies yang aktif
        if (! empty($input['job_title'])) {
            $rawTitle = trim((string) $input['job_title']);

            // 1. Pencarian langsung (substring / exact)
            $matched = JobVacancies::active()->where('title', 'like', '%'.$rawTitle.'%')->first();

            // 2. Pencarian fleksibel (mengabaikan spasi, tanda hubung, huruf besar/kecil)
            if (! $matched) {
                $cleanSearch = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $rawTitle));
                if (! empty($cleanSearch)) {
                    $matched = JobVacancies::active()->get()->first(function ($vacancy) use ($cleanSearch) {
                        $cleanDbTitle = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $vacancy->title));

                        return str_contains($cleanSearch, $cleanDbTitle) || str_contains($cleanDbTitle, $cleanSearch);
                    });
                }
            }

            if ($matched) {
                $resolvedVacancyId = $matched->id;
            }
        }

        // B. Jika job_title belum cocok, tetapi ada job_vacancy_id eksplisit yang aktif di DB
        if ($resolvedVacancyId === 0 && ! empty($input['job_vacancy_id']) && is_numeric($input['job_vacancy_id'])) {
            $candidateId = (int) $input['job_vacancy_id'];
            if ($candidateId > 0 && JobVacancies::active()->where('id', $candidateId)->exists()) {
                $resolvedVacancyId = $candidateId;
            }
        }

        // Nilai akhir: berisi ID lowongan jika cocok, atau 0 jika tidak ketemu
        $input['job_vacancy_id'] = $resolvedVacancyId;

        Log::info('JobPortalIngestionController incoming request', [
            'content_type' => $request->header('Content-Type'),
            'input' => $input,
            'raw_content' => $rawContent,
        ]);

        $validator = Validator::make($input, [
            'job_vacancy_id' => 'nullable|integer',
            'job_title' => 'nullable|string|max:255',
            'candidate_name' => 'required|string|max:255',
            'candidate_email' => 'required|email|not_in:noreply@employer.seek.com',
            'candidate_phone' => 'nullable|string|max:20',
            'cv_url' => 'nullable|url',
            'source' => 'nullable|string|max:100',
        ], [
            'candidate_name.required' => 'Kolom candidate_name wajib diisi.',
            'candidate_email.required' => 'Kolom candidate_email wajib diisi.',
            'candidate_email.email' => 'Format email kandidat tidak valid.',
            'cv_url.url' => 'Kolom cv_url harus berupa URL/link yang valid (awalan http:// atau https://).',
        ]);

        if ($validator->fails()) {
            $errorList = $validator->errors()->all();
            $errorMessage = 'Validasi gagal: '.implode('; ', $errorList);

            if (empty($input) || (count($input) === 1 && isset($input['job_vacancy_id']))) {
                $errorMessage .= ' (Data yang diterima server KOSONG. Pastikan bagian Data pada Webhooks Zapier telah diisi).';
            }

            Log::warning('JobPortalIngestionController validation failed', [
                'errors' => $validator->errors()->toArray(),
                'input' => $input,
                'raw_content' => $rawContent,
            ]);

            return response()->json([
                'message' => $errorMessage,
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $candidateName = trim((string) preg_replace('/\s+(melalui|via)\s+(SEEK|Jobstreet)/i', '', $validated['candidate_name']));
        $normalizedEmail = CvParserService::sanitizeCandidateEmail($validated['candidate_email']);

        $candidate = app(CandidateResolutionService::class)->findOrCreateCandidate([
            'name' => $candidateName,
            'email' => $normalizedEmail !== '' ? $normalizedEmail : $validated['candidate_email'],
            'phone' => $validated['candidate_phone'] ?? '-',
            'age' => $validated['candidate_age'] ?? 0,
            'location' => $validated['candidate_location'] ?? '-',
        ]);

        $application = Applications::create([
            'candidate_id' => $candidate->id,
            'job_vacant_id' => (! empty($validated['job_vacancy_id']) && (int) $validated['job_vacancy_id'] > 0)
                ? (int) $validated['job_vacancy_id']
                : null,
            'status' => 'applied',
            'source' => $validated['source'] ?? 'API',
        ]);

        // Prioritas 1: Jika mengirimkan file langsung melalui multipart ('file', 'attachment', 'cv')
        $uploadedFile = $request->file('file') ?? $request->file('attachment') ?? $request->file('cv') ?? null;
        if ($uploadedFile && $uploadedFile->isValid()) {
            $rawContent = file_get_contents($uploadedFile->getRealPath());
            $resolved = $this->resolveCvContent($rawContent, $uploadedFile->getClientOriginalExtension() ?: 'pdf');

            $filename = Str::slug($candidate->name).'-'.time().'.'.$resolved['extension'];
            $filePath = 'cv/'.$filename;

            Storage::disk('public')->put($filePath, $resolved['content']);
            Storage::disk('local')->put($filePath, $resolved['content']);

            CandidateDocuments::create([
                'candidate_id' => $candidate->id,
                'type' => 'cv',
                'filename' => $resolved['original_name'] ?: $filename,
                'file_path' => $filePath,
            ]);

            ParseAndScoreCvJob::dispatch($application->id);
        } elseif (! empty($validated['cv_url'])) {
            // Prioritas 2: Jika Zapier mengirimkan URL file CV
            $cvUrl = $validated['cv_url'];
            $urlExtension = pathinfo(parse_url($cvUrl, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'pdf';

            if (str_contains($urlExtension, '?')) {
                $urlExtension = explode('?', $urlExtension)[0];
            }

            try {
                $response = Http::get($cvUrl);

                if (! $response->successful()) {
                    return response()->json([
                        'message' => 'Failed to download CV from the provided URL.',
                        'error' => $response->status(),
                    ], 422);
                }

                $resolved = $this->resolveCvContent($response->body(), $urlExtension);

                $filename = Str::slug($candidate->name).'-'.time().'.'.$resolved['extension'];
                $filePath = 'cv/'.$filename;

                Storage::disk('public')->put($filePath, $resolved['content']);
                Storage::disk('local')->put($filePath, $resolved['content']);

                CandidateDocuments::create([
                    'candidate_id' => $candidate->id,
                    'type' => 'CV',
                    'filename' => $resolved['original_name'] ?: $filename,
                    'file_path' => $filePath,
                ]);

                ParseAndScoreCvJob::dispatch($application->id);
            } catch (\Exception $e) {
                return response()->json([
                    'message' => 'Failed to download CV due to network error.',
                    'error' => $e->getMessage(),
                ], 422);
            }
        }

        return response()->json([
            'message' => 'Application ingested successfully.',
            'application_id' => $application->id,
        ], 201);
    }

    /**
     * Resolves the CV file content and extension.
     * If the payload is a ZIP archive (bundled by Zapier when multiple attachments exist),
     * it extracts and prioritizes the PDF document from inside the archive.
     *
     * @return array{content: string, extension: string, original_name: ?string}
     */
    private function resolveCvContent(string $rawContent, string $fallbackExtension = 'pdf'): array
    {
        $isZip = strtolower($fallbackExtension) === 'zip' || str_starts_with($rawContent, "PK\x03\x04");

        if (! $isZip || ! class_exists(\ZipArchive::class)) {
            $ext = strtolower($fallbackExtension);
            if ($ext === 'zip' || empty($ext)) {
                $ext = 'pdf';
            }

            return [
                'content' => $rawContent,
                'extension' => $ext,
                'original_name' => null,
            ];
        }

        $tempZipPath = tempnam(sys_get_temp_dir(), 'zapier_zip_');
        file_put_contents($tempZipPath, $rawContent);

        $zip = new \ZipArchive;
        if ($zip->open($tempZipPath) === true) {
            $pdfIndex = -1;
            $docIndex = -1;
            $bestName = null;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'] ?? '';

                // Abaikan folder atau file sistem (__MACOSX, .DS_Store)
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
                    Log::info('JobPortalIngestionController: Extracted document from ZIP archive', [
                        'filename' => $bestName,
                        'extension' => $chosenExt,
                        'size' => strlen($extractedContent),
                    ]);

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

        return [
            'content' => $rawContent,
            'extension' => 'pdf',
            'original_name' => null,
        ];
    }
}
