<?php

namespace App\Services;

use App\Models\JobVacancies;

class JobVacancyResolutionService
{
    /**
     * Daftar kata penghubung dan kata pengisi yang diabaikan saat pencocokan judul lowongan.
     *
     * @var array<int, string>
     */
    protected array $stopwords = [
        'and', 'dan', 'for', 'untuk', 'di', 'at', 'ke', 'the', 'of', 'in', 'with', 'dengan',
        'lamaran', 'lowongan', 'posisi', 'position', 'apply', 'applied', 'application',
        'pekerjaan', 'kerja', 'melamar', 'ethical', 'pt', 'cv', 'tbk',
    ];

    /**
     * Pemetaan singkatan dan sinonim jabatan kerja (hanya diekspansi pada level token utuh).
     *
     * @var array<string, array<int, string>>
     */
    protected array $abbreviations = [
        'spv' => ['supervisor'],
        'me' => ['marketing', 'executive'],
        'socmed' => ['social', 'media'],
        'sosmed' => ['social', 'media'],
        'marcom' => ['marketing', 'communication'],
        'marcomm' => ['marketing', 'communication'],
        'comben' => ['compensation', 'benefit'],
        'cnb' => ['compensation', 'benefit'],
        'compben' => ['compensation', 'benefit'],
        'ecommerce' => ['ecommerce'],
        'mgr' => ['manager'],
        'sr' => ['senior'],
        'jr' => ['junior'],
        'ops' => ['operation'],
        'operations' => ['operation'],
        'internship' => ['intern'],
        'magang' => ['intern'],
    ];

    /**
     * Kata level/jenjang generik yang tidak cukup untuk meloloskan pencocokan tanpa kecocokan fungsi inti.
     *
     * @var array<int, string>
     */
    protected array $rankTokens = [
        'staff', 'officer', 'executive', 'specialist', 'manager', 'supervisor',
        'lead', 'leader', 'intern', 'admin', 'senior', 'junior', 'assistant', 'coordinator',
    ];

    /**
     * Daftar kota/wilayah untuk validasi kesesuaian area penempatan lowongan.
     * Diurutkan dari frasa multi-kata terpanjang agar Jakarta Selatan terdeteksi sebelum Jakarta.
     *
     * @var array<int, string>
     */
    protected array $cities = [
        'jakarta selatan', 'jakarta barat', 'jakarta pusat', 'jakarta timur', 'jakarta utara',
        'tangerang selatan', 'bandar lampung', 'jabodetabek',
        'jakarta', 'bandung', 'tegal', 'makassar', 'surabaya', 'medan',
        'bekasi', 'tangerang', 'bogor', 'depok', 'semarang', 'yogyakarta',
        'jogja', 'kendari', 'cimahi', 'bali', 'denpasar', 'palembang',
        'malang', 'solo', 'surakarta', 'batam', 'pekanbaru', 'pontianak',
        'banjarmasin', 'manado', 'lampung', 'padang', 'cirebon', 'karawang',
        'cikarang', 'sidoarjo', 'balikpapan', 'samarinda', 'mataram',
    ];

    /**
     * Mencocokkan judul posisi kandidat ke data JobVacancies yang aktif.
     * Mengembalikan ID lowongan yang cocok, atau 0 jika tidak sesuai / tidak ditemukan.
     */
    public function resolve(?string $rawTitle): int
    {
        if ($rawTitle === null || trim($rawTitle) === '') {
            return 0;
        }

        $cleanTitle = trim($rawTitle);
        $activeVacancies = JobVacancies::active()->get(['id', 'title']);

        if ($activeVacancies->isEmpty()) {
            return 0;
        }

        // 1. Cek kecocokan langsung exact case-insensitive atau exact setelah normalisasi karakter
        $candNormalizedExact = $this->normalizeForExactComparison($cleanTitle);
        foreach ($activeVacancies as $vacancy) {
            if (strtolower($vacancy->title) === strtolower($cleanTitle)) {
                return $vacancy->id;
            }

            if ($candNormalizedExact !== '' && strlen($candNormalizedExact) >= 4
                && $this->normalizeForExactComparison($vacancy->title) === $candNormalizedExact) {
                return $vacancy->id;
            }
        }

        // 2. Ekstrak kota dan token inti kandidat
        $candCities = $this->extractCities($cleanTitle);
        $candTokens = $this->tokenizeRole($cleanTitle, $candCities);

        if (empty($candTokens)) {
            return 0;
        }

        $scoredMatches = [];

        foreach ($activeVacancies as $vacancy) {
            $vacCities = $this->extractCities($vacancy->title);

            // Jika kedua pihak menyebut kota namun tidak ada kecocokan kota, diskualifikasi
            if (! empty($vacCities) && ! empty($candCities) && ! $this->hasCityIntersection($candCities, $vacCities)) {
                continue;
            }

            $vacTokens = $this->tokenizeRole($vacancy->title, $vacCities);
            if (empty($vacTokens)) {
                continue;
            }

            $evaluation = $this->evaluateTokenSimilarity($candTokens, $vacTokens);
            if ($evaluation === null) {
                continue;
            }

            $cityBonus = (! empty($vacCities) && ! empty($candCities) && $this->hasCityIntersection($candCities, $vacCities))
                ? 0.15
                : 0.0;

            $finalScore = $evaluation['score'] + $cityBonus;

            $scoredMatches[] = [
                'id' => $vacancy->id,
                'score' => $finalScore,
                'city_matched' => $cityBonus > 0,
                'has_city' => ! empty($vacCities),
            ];
        }

        if (empty($scoredMatches)) {
            return 0;
        }

        usort($scoredMatches, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $topScore = $scoredMatches[0]['score'];
        $topMatches = array_values(array_filter(
            $scoredMatches,
            fn (array $m): bool => abs($m['score'] - $topScore) < 0.0001
        ));

        // Jika kandidat tidak menyebut kota dan terdapat beberapa posisi identik dengan kota berbeda yang seri di skor tertinggi, jangan asal pilih
        if (empty($candCities) && count($topMatches) > 1) {
            $allHaveDifferentCities = count(array_filter($topMatches, fn (array $m): bool => $m['has_city'])) > 1;
            if ($allHaveDifferentCities) {
                return 0;
            }
        }

        return (int) $topMatches[0]['id'];
    }

    /**
     * Mengevaluasi kemiripan antara token kandidat dan token lowongan beserta toleransi typo ringan.
     *
     * @param  array<int, string>  $candTokens
     * @param  array<int, string>  $vacTokens
     * @return array{score: float}|null
     */
    protected function evaluateTokenSimilarity(array $candTokens, array $vacTokens): ?array
    {
        $matchedCandCount = 0;
        $matchedVacIndices = [];
        $exactMatchCount = 0;

        foreach ($candTokens as $cToken) {
            $bestVacIdx = null;
            $bestIsExact = false;

            foreach ($vacTokens as $vIdx => $vToken) {
                if ($this->tokensMatch($cToken, $vToken, $isExact)) {
                    if ($isExact) {
                        $bestVacIdx = $vIdx;
                        $bestIsExact = true;
                        break;
                    }
                    if ($bestVacIdx === null) {
                        $bestVacIdx = $vIdx;
                    }
                }
            }

            if ($bestVacIdx !== null) {
                $matchedCandCount++;
                $matchedVacIndices[$bestVacIdx] = true;
                if ($bestIsExact) {
                    $exactMatchCount++;
                }
            }
        }

        if ($matchedCandCount === 0) {
            return null;
        }

        $vacDomainTokens = array_values(array_diff($vacTokens, $this->rankTokens));
        $matchedVacDomainCount = 0;
        foreach (array_keys($matchedVacIndices) as $vIdx) {
            if (! in_array($vacTokens[$vIdx], $this->rankTokens, true)) {
                $matchedVacDomainCount++;
            }
        }

        // Cegah kecocokan hanya karena kata level generik (misal "staff" atau "intern") tanpa fungsi inti
        if (! empty($vacDomainTokens) && $matchedVacDomainCount === 0) {
            return null;
        }

        $candidateCoverage = $matchedCandCount / count($candTokens);
        $vacancyCoverage = count($matchedVacIndices) / count($vacTokens);

        if ($candidateCoverage < 0.65 || $vacancyCoverage < 0.50) {
            return null;
        }

        $exactBonus = ($exactMatchCount / count($candTokens)) * 0.05;
        $score = ($candidateCoverage * 0.55) + ($vacancyCoverage * 0.45) + $exactBonus;

        return ['score' => $score];
    }

    /**
     * Membandingkan dua token secara eksak atau fuzzy (Levenshtein untuk typo ringan).
     */
    protected function tokensMatch(string $candToken, string $vacToken, ?bool &$isExact = false): bool
    {
        if ($candToken === $vacToken) {
            $isExact = true;

            return true;
        }

        $isExact = false;
        $minLen = min(strlen($candToken), strlen($vacToken));

        if ($minLen >= 7 && levenshtein($candToken, $vacToken) <= 2) {
            return true;
        }

        if ($minLen >= 5 && levenshtein($candToken, $vacToken) <= 1) {
            return true;
        }

        return false;
    }

    /**
     * Mengekstrak nama kota/area yang muncul sebagai kata utuh pada teks judul posisi.
     *
     * @return array<int, string>
     */
    public function extractCities(string $text): array
    {
        $lower = strtolower(preg_replace('/[_\-\(\)\[\],\.\/]+/', ' ', $text));
        $found = [];

        foreach ($this->cities as $city) {
            if (preg_match('/\b'.preg_quote($city, '/').'\b/', $lower)) {
                $found[] = $city;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Memeriksa apakah dua daftar kota memiliki irisan area yang cocok.
     *
     * @param  array<int, string>  $candCities
     * @param  array<int, string>  $vacCities
     */
    protected function hasCityIntersection(array $candCities, array $vacCities): bool
    {
        foreach ($candCities as $cCity) {
            foreach ($vacCities as $vCity) {
                if ($cCity === $vCity) {
                    return true;
                }
                // Izinkan "jakarta" cocok dengan "jakarta selatan" dst.
                if ((str_contains($cCity, $vCity) || str_contains($vCity, $cCity))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Memecah judul posisi menjadi token inti setelah menghapus kota, stopword, dan mengekspansi singkatan.
     *
     * @param  array<int, string>  $citiesToStrip
     * @return array<int, string>
     */
    public function tokenizeRole(string $text, array $citiesToStrip = []): array
    {
        $normalized = strtolower($text);
        $normalized = str_replace(['e-commerce', 'e commerce'], 'ecommerce', $normalized);
        $normalized = str_replace(['c&b', 'c & b'], 'comben', $normalized);

        foreach ($citiesToStrip as $city) {
            $normalized = (string) preg_replace('/\b'.preg_quote($city, '/').'\b/', ' ', $normalized);
        }

        $normalized = (string) preg_replace('/[^a-z0-9]+/', ' ', $normalized);
        $rawTokens = preg_split('/\s+/', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($rawTokens)) {
            return [];
        }

        $expanded = [];
        foreach ($rawTokens as $token) {
            if (in_array($token, $this->stopwords, true) || is_numeric($token)) {
                continue;
            }

            if (isset($this->abbreviations[$token])) {
                foreach ($this->abbreviations[$token] as $expToken) {
                    $expanded[] = $expToken;
                }
            } else {
                $expanded[] = $token;
            }
        }

        return array_values(array_unique($expanded));
    }

    /**
     * Menormalisasi string untuk perbandingan exact (menghilangkan simbol non-alfanumerik).
     */
    protected function normalizeForExactComparison(string $text): string
    {
        $normalized = strtolower($text);
        $normalized = str_replace(['&', '+'], ' ', $normalized);
        $normalized = (string) preg_replace('/\b(and|dan)\b/', ' ', $normalized);

        return (string) preg_replace('/[^a-z0-9]/', '', $normalized);
    }
}
