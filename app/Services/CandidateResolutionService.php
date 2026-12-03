<?php

namespace App\Services;

use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\CandidateEducations;
use App\Models\CandidateExperiences;
use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Models\EmailIngestionLogs;
use Illuminate\Support\Facades\DB;

class CandidateResolutionService
{
    /**
     * Mencari kandidat yang sudah ada berdasarkan email, riwayat log ingesti email, atau nomor telepon,
     * dan hanya membuat rekaman baru jika belum ditemukan kecocokan.
     *
     * @param  array{name: string, email: string, phone?: ?string, age?: int, location?: ?string}  $attributes
     */
    public function findOrCreateCandidate(array $attributes): Candidates
    {
        $normalizedEmail = CvParserService::sanitizeCandidateEmail($attributes['email'] ?? '');
        $normalizedPhone = $this->normalizePhone($attributes['phone'] ?? null);

        $existing = $this->findExistingCandidate($normalizedEmail, $normalizedPhone);
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($attributes, $normalizedEmail, $normalizedPhone): Candidates {
            $existing = $this->findExistingCandidate($normalizedEmail, $normalizedPhone);
            if ($existing) {
                return $existing;
            }

            $cleanName = CvParserService::sanitizeCandidateName($attributes['name'] ?? '');

            return Candidates::create([
                'name' => $cleanName !== '' ? $cleanName : 'New Candidate',
                'email' => $normalizedEmail !== '' ? $normalizedEmail : trim((string) ($attributes['email'] ?? '')),
                'phone' => ! empty($attributes['phone']) ? trim((string) $attributes['phone']) : '-',
                'age' => (int) ($attributes['age'] ?? 0),
                'location' => ! empty($attributes['location']) ? trim((string) $attributes['location']) : '-',
            ]);
        });
    }

    /**
     * Mencari kandidat yang sudah ada di database melalui:
     * 1. Email pada tabel candidates (case-insensitive & trimmed)
     * 2. Riwayat sender / candidate_email pada email_ingestion_logs
     * 3. Nomor telepon terstandarisasi (>= 9 digit)
     */
    public function findExistingCandidate(?string $normalizedEmail, ?string $normalizedPhone = null): ?Candidates
    {
        $email = CvParserService::sanitizeCandidateEmail($normalizedEmail);

        if ($email !== '') {
            $byEmail = Candidates::whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();
            if ($byEmail) {
                return $byEmail;
            }

            // Cek riwayat log email jika email pengirim berbeda dengan email di CV yang sebelumnya telah menimpa candidates.email
            $logWithCandidate = EmailIngestionLogs::with('application.candidate')
                ->whereNotNull('application_id')
                ->where(function ($query) use ($email) {
                    $query->whereRaw('LOWER(TRIM(candidate_email)) = ?', [$email])
                        ->orWhereRaw('LOWER(TRIM(sender)) = ?', [$email]);
                })
                ->orderByDesc('id')
                ->first();

            if ($logWithCandidate?->application?->candidate) {
                return $logWithCandidate->application->candidate;
            }
        }

        if ($normalizedPhone !== null && strlen($normalizedPhone) >= 9) {
            $candidates = Candidates::where('phone', '!=', '-')
                ->whereNotNull('phone')
                ->get(['id', 'phone']);

            foreach ($candidates as $candidate) {
                if ($this->normalizePhone($candidate->phone) === $normalizedPhone) {
                    return Candidates::find($candidate->id);
                }
            }
        }

        return null;
    }

    /**
     * Menggabungkan seluruh relasi dan informasi kandidat duplikat ke kandidat target secara atomik,
     * lalu menghapus rekaman duplikat.
     */
    public function mergeInto(Candidates $duplicate, Candidates $target): Candidates
    {
        if ($duplicate->id === $target->id) {
            return $target;
        }

        return DB::transaction(function () use ($duplicate, $target): Candidates {
            $target->refresh();
            $duplicate->refresh();

            // 1. Pindahkan seluruh lamaran kerja ke kandidat target
            Applications::where('candidate_id', $duplicate->id)
                ->update(['candidate_id' => $target->id]);

            // 2. Pindahkan dokumen kandidat sambil mencegah duplikasi dokumen dengan type dan filename identik
            $existingDocs = CandidateDocuments::where('candidate_id', $target->id)
                ->get(['type', 'filename'])
                ->map(fn (CandidateDocuments $doc) => strtolower((string) $doc->type).'|'.strtolower((string) $doc->filename))
                ->all();

            foreach ($duplicate->documents()->get() as $doc) {
                $docKey = strtolower((string) $doc->type).'|'.strtolower((string) $doc->filename);
                if (in_array($docKey, $existingDocs, true)) {
                    $doc->delete();
                } else {
                    $doc->update(['candidate_id' => $target->id]);
                    $existingDocs[] = $docKey;
                }
            }

            // 3. Pindahkan pendidikan, pengalaman, dan keahlian jika kandidat target belum memilikinya
            if ($target->educations()->count() === 0) {
                CandidateEducations::where('candidate_id', $duplicate->id)
                    ->update(['candidate_id' => $target->id]);
            }

            if ($target->experiences()->count() === 0) {
                CandidateExperiences::where('candidate_id', $duplicate->id)
                    ->update(['candidate_id' => $target->id]);
            }

            $existingSkillIds = CandidateSkills::where('candidate_id', $target->id)
                ->pluck('skill_id')
                ->all();

            foreach ($duplicate->skills()->get() as $dupSkill) {
                if (in_array($dupSkill->skill_id, $existingSkillIds, true)) {
                    $dupSkill->delete();
                } else {
                    $dupSkill->update(['candidate_id' => $target->id]);
                    $existingSkillIds[] = $dupSkill->skill_id;
                }
            }

            // 4. Lengkapi data pribadi target apabila masih kosong atau bernilai placeholder
            $targetUpdates = [];
            if ($this->isPlaceholderName($target->name) && ! $this->isPlaceholderName($duplicate->name)) {
                $targetUpdates['name'] = $duplicate->name;
            }
            if ((empty($target->phone) || $target->phone === '-') && ! empty($duplicate->phone) && $duplicate->phone !== '-') {
                $targetUpdates['phone'] = $duplicate->phone;
            }
            if ((empty($target->location) || $target->location === '-') && ! empty($duplicate->location) && $duplicate->location !== '-') {
                $targetUpdates['location'] = $duplicate->location;
            }
            if (empty($target->age) && ! empty($duplicate->age)) {
                $targetUpdates['age'] = $duplicate->age;
            }

            if (! empty($targetUpdates)) {
                $target->update($targetUpdates);
            }

            // 5. Hapus rekaman kandidat duplikat setelah seluruh relasi dipindahkan
            $duplicate->delete();

            return $target->fresh();
        });
    }

    /**
     * Menormalisasi nomor telepon Indonesia/internasional menjadi format digit 08... untuk pembandingan konsisten.
     */
    public function normalizePhone(?string $phone): ?string
    {
        if (empty($phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if (! is_string($digits) || $digits === '') {
            return null;
        }

        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
    }

    /**
     * Mengecek apakah nama kandidat masih berupa placeholder sementara.
     */
    protected function isPlaceholderName(?string $name): bool
    {
        $clean = strtolower(trim((string) $name));

        return $clean === '' || in_array($clean, ['new candidate', 'candidate', '-'], true);
    }
}
