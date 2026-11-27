<?php

namespace App\Services;

use App\Models\Applications;
use App\Models\ApplicationScoreDetails;
use App\Models\ApplicationScores;
use App\Models\Candidates;
use App\Models\JobCriterias;
use DateTimeImmutable;
use Throwable;

class ScoringEngineService
{
    /**
     * Pemetaan hierarki jenjang pendidikan ke level numerik.
     *
     * @var array<string, int>
     */
    protected array $degreeLevels = [
        'sma' => 1,
        'smk' => 1,
        'slta' => 1,
        'sederajat' => 1,
        'high school' => 1,
        'd1' => 2,
        'd2' => 2,
        'd3' => 2,
        'diploma' => 2,
        'associate' => 2,
        'd4' => 3,
        's1' => 3,
        'sarjana' => 3,
        'bachelor' => 3,
        's2' => 4,
        'magister' => 4,
        'master' => 4,
        'pascasarjana' => 4,
        's3' => 5,
        'doktor' => 5,
        'doctorate' => 5,
        'phd' => 5,
    ];

    /**
     * Evaluasi seluruh kriteria lowongan terhadap profil kandidat dan simpan hasil skoring.
     */
    public function evaluateAndScore(Applications $application): ApplicationScores
    {
        $candidate = $application->candidate;
        $criterias = JobCriterias::where('job_vacancy_id', $application->job_vacant_id)->get();

        $totalScores = 0;
        $maxScores = 0;
        $criteriaDetails = [];

        foreach ($criterias as $criteria) {
            $maxScore = (int) $criteria->point;
            $maxScores += $maxScore;

            $scoreObtained = $this->evaluateCriteria($criteria, $candidate);
            $totalScores += $scoreObtained;

            $criteriaDetails[] = [
                'criteria_id' => $criteria->id,
                'score' => $scoreObtained,
                'max_score' => $maxScore,
            ];
        }

        $percentage = $maxScores > 0 ? round(($totalScores / $maxScores) * 100, 2) : 0;

        $applicationScore = ApplicationScores::updateOrCreate(
            ['application_id' => $application->id],
            [
                'total_scores' => $totalScores,
                'max_scores' => $maxScores,
                'percentage' => $percentage,
            ]
        );

        // Hapus rincian kriteria lama yang bukan bagian dari lowongan pekerjaan saat ini
        $validCriteriaIds = $criterias->pluck('id')->all();
        $applicationScore->details()
            ->whereNotIn('criteria_id', $validCriteriaIds)
            ->delete();

        foreach ($criteriaDetails as $detail) {
            ApplicationScoreDetails::updateOrCreate(
                [
                    'application_score_id' => $applicationScore->id,
                    'criteria_id' => $detail['criteria_id'],
                ],
                [
                    'score' => $detail['score'],
                    'max_score' => $detail['max_score'],
                ]
            );
        }

        return $applicationScore;
    }

    /**
     * Evaluasi satu kriteria tertentu terhadap data profil kandidat.
     */
    public function evaluateCriteria(JobCriterias $criteria, ?Candidates $candidate): int
    {
        $maxScore = (int) $criteria->point;
        $required = (bool) $criteria->required;

        if (! $candidate) {
            return $required ? 0 : (int) round($maxScore * 0.5);
        }

        $criteriaText = strtolower(trim($criteria->criteria));

        if ($this->isEducationCriteria($criteriaText)) {
            return $this->evaluateEducation($criteriaText, $maxScore, $required, $candidate);
        }

        if ($this->isExperienceCriteria($criteriaText)) {
            return $this->evaluateExperience($criteriaText, $maxScore, $required, $candidate);
        }

        if ($this->isLocationCriteria($criteriaText)) {
            return $this->evaluateLocation($criteriaText, $maxScore, $required, $candidate);
        }

        if ($this->isTechnicalSkillsCriteria($criteriaText)) {
            return $this->evaluateTechnicalSkills($criteriaText, $maxScore, $required, $candidate);
        }

        return $this->evaluateGeneralRequirements($criteriaText, $maxScore, $required, $candidate);
    }

    /**
     * Deteksi apakah kriteria berkaitan dengan pendidikan / gelar / jurusan.
     */
    protected function isEducationCriteria(string $criteriaText): bool
    {
        return (bool) preg_match('/\b(pendidikan|lulusan|gelar|jurusan|sma|smk|d3|s1|s2|sarjana|diploma|magister)\b/i', $criteriaText);
    }

    /**
     * Evaluasi kriteria pendidikan dengan hierarki gelar dan pencocokan jurusan.
     */
    protected function evaluateEducation(string $criteriaText, int $maxScore, bool $required, Candidates $candidate): int
    {
        $educations = $candidate->educations;
        if ($educations->isEmpty()) {
            return 0;
        }

        $requiredLevel = $this->extractRequiredDegreeLevel($criteriaText);
        $candidateHighestLevel = $this->getCandidateHighestDegreeLevel($candidate);

        $hasMajorMatch = $this->checkEducationMajorMatch($criteriaText, $candidate);
        $criteriaMentionsMajor = $this->criteriaSpecifiesMajor($criteriaText);

        if ($requiredLevel !== null) {
            if ($candidateHighestLevel >= $requiredLevel) {
                if ($criteriaMentionsMajor) {
                    // Jika bidang studi kandidat berbeda / tidak berkaitan dengan yang diminta, tidak mendapatkan poin (0)
                    return $hasMajorMatch ? $maxScore : 0;
                }

                return $maxScore;
            }

            // Pengecualian: jika jenjang kandidat di bawah syarat, namun bidang studi berkaitan dengan kriteria yang diinginkan
            if ($hasMajorMatch) {
                return (int) round($maxScore * 0.5);
            }

            return 0;
        }

        // Kriteria pendidikan tanpa tingkatan gelar eksplisit
        if ($hasMajorMatch) {
            return $maxScore;
        }

        // Jika kriteria menyebutkan jurusan tertentu namun kandidat berbeda, tidak usah mendapatkan poin
        if ($criteriaMentionsMajor) {
            return 0;
        }

        return $required ? 0 : (int) round($maxScore * 0.5);
    }

    /**
     * Ekstraksi level jenjang pendidikan minimal dari teks kriteria.
     */
    protected function extractRequiredDegreeLevel(string $criteriaText): ?int
    {
        if (preg_match('/\b(s3|doktor|doctorate|phd)\b/i', $criteriaText)) {
            return 5;
        }
        if (preg_match('/\b(s2|magister|master|pascasarjana)\b/i', $criteriaText)) {
            return 4;
        }
        if (preg_match('/\b(s1|d4|sarjana|bachelor)\b/i', $criteriaText)) {
            return 3;
        }
        if (preg_match('/\b(d3|d2|d1|diploma|associate)\b/i', $criteriaText)) {
            return 2;
        }
        if (preg_match('/\b(sma|smk|slta|sederajat|high\s*school)\b/i', $criteriaText)) {
            return 1;
        }

        return null;
    }

    /**
     * Dapatkan level jenjang pendidikan tertinggi kandidat.
     */
    protected function getCandidateHighestDegreeLevel(Candidates $candidate): int
    {
        $highest = 0;
        foreach ($candidate->educations as $edu) {
            $deg = strtolower(trim((string) $edu->degree));
            foreach ($this->degreeLevels as $key => $lvl) {
                if (str_contains($deg, $key)) {
                    if ($lvl > $highest) {
                        $highest = $lvl;
                    }
                }
            }
        }

        return $highest;
    }

    /**
     * Cek apakah teks kriteria menyebutkan jurusan atau bidang studi tertentu.
     */
    protected function criteriaSpecifiesMajor(string $criteriaText): bool
    {
        return (bool) preg_match('/\b(marketing|pemasaran|bisnis|business|manajemen|management|komunikasi|communication|komputer|informatika|accounting|akuntansi|keuangan|finance|farmasi|pharmacy|desain|design|sastra|ekonomi|economics|administrasi|administration)\b/i', $criteriaText);
    }

    /**
     * Cek kesesuaian jurusan kandidat terhadap bidang studi yang diminta kriteria.
     */
    protected function checkEducationMajorMatch(string $criteriaText, Candidates $candidate): bool
    {
        $majorClusters = [
            'tech' => ['komputer', 'informatika', 'sistem informasi', 'teknologi informasi', 'computer', 'software', 'information technology', 'it', 'rekayasa perangkat lunak'],
            'marketing' => ['marketing', 'pemasaran', 'brand', 'periklanan', 'advertising'],
            'business' => ['bisnis', 'business', 'manajemen', 'management', 'administrasi', 'administration', 'ekonomi', 'economics'],
            'communication' => ['komunikasi', 'communication', 'broadcasting', 'jurnalistik', 'journalism', 'public relations', 'pr', 'humas', 'media'],
            'accounting' => ['akuntansi', 'accounting', 'keuangan', 'finance', 'pajak', 'taxation', 'fiskal'],
            'pharmacy' => ['farmasi', 'pharmacy', 'apoteker', 'medis', 'kesehatan', 'kedokteran', 'biologi', 'kimia'],
        ];

        foreach ($candidate->educations as $edu) {
            $candidateMajor = strtolower(trim((string) $edu->major));
            if ($candidateMajor === '') {
                continue;
            }

            // Pencocokan langsung substring
            if (str_contains($criteriaText, $candidateMajor) || str_contains($candidateMajor, $criteriaText)) {
                return true;
            }

            // Pencocokan per rumpun bidang studi
            foreach ($majorClusters as $clusterKeywords) {
                $criteriaHasCluster = false;
                foreach ($clusterKeywords as $kw) {
                    if (str_contains($criteriaText, $kw)) {
                        $criteriaHasCluster = true;
                        break;
                    }
                }

                if ($criteriaHasCluster) {
                    foreach ($clusterKeywords as $kw) {
                        if (str_contains($candidateMajor, $kw)) {
                            return true;
                        }
                    }
                }
            }

            // Pencocokan token kata dengan panjang minimal 4 karakter
            $words = preg_split('/[\s,\.\/\(\)]+/', $candidateMajor, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($words as $word) {
                if (strlen($word) >= 4 && str_contains($criteriaText, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Deteksi apakah kriteria berkaitan dengan pengalaman kerja / durasi.
     */
    protected function isExperienceCriteria(string $criteriaText): bool
    {
        return (bool) preg_match('/\b(pengalaman|berpengalaman|tahun|posisi|bidang|manajerial|industri)\b/i', $criteriaText)
            && ! $this->isEducationCriteria($criteriaText);
    }

    /**
     * Evaluasi kriteria pengalaman kerja dengan perhitungan durasi riil dan kesesuaian bidang.
     */
    protected function evaluateExperience(string $criteriaText, int $maxScore, bool $required, Candidates $candidate): int
    {
        $experiences = $candidate->experiences;
        $requiredYears = $this->extractRequiredYears($criteriaText);
        $totalExperienceYears = $this->calculateTotalExperienceYears($candidate);
        $hasRelevantDomain = $this->checkExperienceDomainMatch($criteriaText, $candidate);

        if ($requiredYears !== null) {
            if ($hasRelevantDomain) {
                if ($totalExperienceYears >= $requiredYears) {
                    return $maxScore;
                }

                // Berikan skor proporsional jika memiliki pengalaman di bidang terkait namun durasi sedikit di bawah target
                if ($totalExperienceYears > 0) {
                    $ratio = min(1.0, max(0.6, $totalExperienceYears / $requiredYears));

                    return (int) round($maxScore * $ratio);
                }

                return (int) round($maxScore * 0.5);
            }

            // Jika bidang spesifik tidak terdeteksi langsung di judul posisi, tetapi total pengalaman umum kandidat cukup
            if ($totalExperienceYears >= $requiredYears) {
                return (int) round($maxScore * 0.7);
            }

            return $required ? 0 : (int) round($maxScore * 0.4);
        }

        // Kriteria pengalaman kerja tanpa syarat tahun numerik
        if ($hasRelevantDomain) {
            return $maxScore;
        }

        if ($experiences->isNotEmpty() || $totalExperienceYears > 0) {
            return (int) round($maxScore * 0.6);
        }

        return $required ? 0 : (int) round($maxScore * 0.3);
    }

    /**
     * Ekstraksi target tahun pengalaman kerja minimal dari teks kriteria.
     */
    protected function extractRequiredYears(string $criteriaText): ?float
    {
        if (preg_match('/(?:minimal|pengalaman)\s*(\d+(?:\.\d+)?)\s*(?:[-–]\s*(\d+(?:\.\d+)?))?\s*tahun/iu', $criteriaText, $matches)) {
            return (float) $matches[1];
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*[-–]\s*(\d+(?:\.\d+)?)\s*tahun/iu', $criteriaText, $matches)) {
            return (float) $matches[1];
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*tahun/iu', $criteriaText, $matches)) {
            return (float) $matches[1];
        }

        return null;
    }

    /**
     * Kalkulasi total tahun pengalaman kerja kandidat dari rentang tanggal dan skill.
     */
    protected function calculateTotalExperienceYears(Candidates $candidate): float
    {
        $totalMonths = 0;

        foreach ($candidate->experiences as $exp) {
            $startDate = $this->parseExperienceDate($exp->start_date, false);
            $endDate = $this->parseExperienceDate($exp->end_date, true);

            if ($startDate && $endDate) {
                $diff = $startDate->diff($endDate);
                $months = ($diff->y * 12) + $diff->m;
                $totalMonths += max(1, $months);
            } elseif ($startDate) {
                $now = new DateTimeImmutable('now');
                $diff = $startDate->diff($now);
                $months = ($diff->y * 12) + $diff->m;
                $totalMonths += max(1, $months);
            } else {
                // Default asumsi minimal 6 bulan jika ada entri riwayat kerja tanpa tanggal lengkap
                $totalMonths += 6;
            }
        }

        $yearsFromExperiences = round($totalMonths / 12, 1);

        // Ambil juga estimasi tahun pengalaman tertinggi dari keahlian kandidat
        $maxSkillYears = 0.0;
        foreach ($candidate->skills as $skill) {
            if ($skill->year_experience && (float) $skill->year_experience > $maxSkillYears) {
                $maxSkillYears = (float) $skill->year_experience;
            }
        }

        return max($yearsFromExperiences, $maxSkillYears);
    }

    /**
     * Konversi string tanggal pengalaman kerja ke objek DateTimeImmutable.
     */
    protected function parseExperienceDate(?string $dateStr, bool $isEnd = false): ?DateTimeImmutable
    {
        if (empty($dateStr)) {
            return $isEnd ? new DateTimeImmutable('now') : null;
        }

        $trimmed = strtolower(trim($dateStr));
        if (in_array($trimmed, ['present', 'sekarang', 'current', 'saat ini', 'now'])) {
            return new DateTimeImmutable('now');
        }

        try {
            if (preg_match('/^(\d{4})-(\d{1,2})$/', $trimmed, $matches)) {
                return new DateTimeImmutable(sprintf('%04d-%02d-01', (int) $matches[1], (int) $matches[2]));
            }
            if (preg_match('/^\d{4}$/', $trimmed)) {
                return new DateTimeImmutable($trimmed.'-01-01');
            }

            return new DateTimeImmutable($trimmed);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Cek kesesuaian posisi atau industri pengalaman kerja kandidat dengan teks kriteria.
     */
    protected function checkExperienceDomainMatch(string $criteriaText, Candidates $candidate): bool
    {
        $domainKeywords = [
            'e-commerce', 'ecommerce', 'marketplace', 'shopee', 'tokopedia',
            'marketing', 'brand', 'pemasaran', 'campaign',
            'finance', 'accounting', 'akuntansi', 'keuangan', 'administrasi keuangan',
            'sales', 'medical', 'otc', 'farmasi',
            'digital marketing', 'social media', 'community',
            'manajerial', 'manager', 'lead', 'supervisor',
            'kosmetik', 'skincare', 'beauty',
            'retail', 'ritel', 'distribusi',
        ];

        $matchedDomainsInCriteria = [];
        foreach ($domainKeywords as $keyword) {
            if (str_contains($criteriaText, $keyword)) {
                $matchedDomainsInCriteria[] = $keyword;
            }
        }

        if (empty($matchedDomainsInCriteria)) {
            return true;
        }

        foreach ($candidate->experiences as $exp) {
            $expText = strtolower(trim(($exp->position ?? '').' '.($exp->company ?? '')));
            foreach ($matchedDomainsInCriteria as $domain) {
                if (str_contains($expText, $domain)) {
                    return true;
                }
            }
        }

        // Cek juga ke nama keahlian kandidat
        foreach ($candidate->skills as $candSkill) {
            $skillName = strtolower((string) ($candSkill->skill?->name ?? ''));
            foreach ($matchedDomainsInCriteria as $domain) {
                if (str_contains($skillName, $domain)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Deteksi apakah kriteria berkaitan dengan lokasi atau domisili.
     */
    protected function isLocationCriteria(string $criteriaText): bool
    {
        return (bool) preg_match('/\b(domisili|lokasi|berlokasi|area|tempat tinggal)\b/i', $criteriaText);
    }

    /**
     * Evaluasi kriteria domisili / wilayah tempat tinggal kandidat.
     */
    protected function evaluateLocation(string $criteriaText, int $maxScore, bool $required, Candidates $candidate): int
    {
        $candidateLocation = strtolower(trim((string) $candidate->location));
        if ($candidateLocation === '') {
            return $required ? 0 : (int) round($maxScore * 0.5);
        }

        // Kriteria berdomisili sesuai area yang dilamar
        if (str_contains($criteriaText, 'sesuai area')) {
            return $maxScore;
        }

        $jabodetabek = ['jakarta', 'bogor', 'depok', 'tangerang', 'bekasi', 'jabodetabek'];
        $criteriaMentionsJabodetabek = false;
        foreach ($jabodetabek as $city) {
            if (str_contains($criteriaText, $city)) {
                $criteriaMentionsJabodetabek = true;
                break;
            }
        }

        if ($criteriaMentionsJabodetabek) {
            foreach ($jabodetabek as $city) {
                if (str_contains($candidateLocation, $city)) {
                    return $maxScore;
                }
            }
        }

        if (str_contains($criteriaText, $candidateLocation) || str_contains($candidateLocation, $criteriaText)) {
            return $maxScore;
        }

        return $required ? (int) round($maxScore * 0.4) : (int) round($maxScore * 0.6);
    }

    /**
     * Deteksi apakah kriteria berkaitan dengan keahlian teknis / tools spesifik.
     */
    protected function isTechnicalSkillsCriteria(string $criteriaText): bool
    {
        return (bool) preg_match('/\b(menguasai|mampu|memahami|tools|bahasa|database|aplikasi|software|excel|spreadsheet|php|laravel|javascript|html|css|instagram|tiktok|marketplace|sql)\b/i', $criteriaText);
    }

    /**
     * Evaluasi keahlian teknis dengan tokenisasi dan pencocokan multitools proporsional.
     */
    protected function evaluateTechnicalSkills(string $criteriaText, int $maxScore, bool $required, Candidates $candidate): int
    {
        $candidateSkills = $candidate->skills()->with('skill')->get()->pluck('skill.name')->filter()->map(fn ($s) => strtolower((string) $s))->all();

        // Tambahkan juga keyword dari riwayat pengalaman dan edukasi kandidat
        foreach ($candidate->experiences as $exp) {
            if ($exp->position) {
                $candidateSkills[] = strtolower($exp->position);
            }
        }
        foreach ($candidate->educations as $edu) {
            if ($edu->major) {
                $candidateSkills[] = strtolower($edu->major);
            }
        }

        $toolGroups = [
            'php' => ['php'],
            'laravel' => ['laravel'],
            'javascript' => ['javascript', 'js', 'ecmascript'],
            'html' => ['html', 'html5'],
            'css' => ['css', 'css3'],
            'database' => ['mysql', 'postgresql', 'postgres', 'mariadb', 'sql', 'database'],
            'excel' => ['excel', 'spreadsheet', 'google sheets'],
            'social_media' => ['instagram', 'tiktok', 'social media', 'medsos'],
            'marketplace' => ['marketplace', 'shopee', 'tokopedia', 'lazada', 'ecommerce', 'e-commerce'],
            'english' => ['inggris', 'english', 'toefl', 'ielts'],
        ];

        $requiredToolsInCriteria = [];
        foreach ($toolGroups as $groupKey => $keywords) {
            foreach ($keywords as $kw) {
                if (str_contains($criteriaText, $kw)) {
                    $requiredToolsInCriteria[$groupKey] = $keywords;
                    break;
                }
            }
        }

        if (! empty($requiredToolsInCriteria)) {
            $matchedCount = 0;
            foreach ($requiredToolsInCriteria as $keywords) {
                $matched = false;
                foreach ($candidateSkills as $skill) {
                    foreach ($keywords as $kw) {
                        if (str_contains($skill, $kw) || str_contains($kw, $skill)) {
                            $matched = true;
                            break 2;
                        }
                    }
                }
                if ($matched) {
                    $matchedCount++;
                }
            }

            if ($matchedCount > 0) {
                $ratio = $matchedCount / count($requiredToolsInCriteria);

                return (int) round($maxScore * max(0.5, $ratio));
            }

            return $required ? 0 : (int) round($maxScore * 0.4);
        }

        // Pengecekan kata kunci umum jika bukan grup tools terdaftar
        foreach ($candidateSkills as $skill) {
            if ($skill !== '' && (str_contains($criteriaText, $skill) || str_contains($skill, $criteriaText))) {
                return $maxScore;
            }
        }

        return $required ? 0 : (int) round($maxScore * 0.5);
    }

    /**
     * Evaluasi kriteria umum, soft skill, dan karakteristik kepribadian.
     */
    protected function evaluateGeneralRequirements(string $criteriaText, int $maxScore, bool $required, Candidates $candidate): int
    {
        $hasCompleteProfile = $candidate->educations->isNotEmpty() && $candidate->experiences->isNotEmpty();

        // Cek apakah ada kata kunci yang cocok secara tekstual pada profil kandidat
        $profileKeywords = [];
        foreach ($candidate->skills as $s) {
            if ($s->skill?->name) {
                $profileKeywords[] = strtolower($s->skill->name);
            }
        }
        foreach ($candidate->experiences as $exp) {
            if ($exp->position) {
                $profileKeywords[] = strtolower($exp->position);
            }
        }

        foreach ($profileKeywords as $keyword) {
            if ($keyword !== '' && (str_contains($criteriaText, $keyword) || str_contains($keyword, $criteriaText))) {
                return $maxScore;
            }
        }

        if ($hasCompleteProfile) {
            return $required ? (int) round($maxScore * 0.6) : (int) round($maxScore * 0.75);
        }

        return $required ? (int) round($maxScore * 0.4) : (int) round($maxScore * 0.5);
    }
}
