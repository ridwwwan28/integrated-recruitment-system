<?php

namespace App\Services;

use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Models\Skills;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use Smalot\PdfParser\Parser as PdfParser;

class CvParserService
{
    /**
     * Parse all structured candidate data from CV text/document.
     * Returns standard array containing personal_info, educations, experiences, and skills.
     *
     * @return array{
     *     personal_info: array{name: ?string, email: ?string, phone: ?string, age: ?int, location: ?string},
     *     educations: array<int, array{degree: string, major: ?string, institution: string}>,
     *     experiences: array<int, array{company: ?string, position: ?string, start_date: ?string, end_date: ?string}>,
     *     skills: array<int, array{name: string, year_experience: int}>
     * }
     */
    public function parseAllCandidateData(Candidates $candidate, ?string $rawText = null): array
    {
        $textToParse = $this->extractRawText($candidate, $rawText);

        // Try AI Parser first if API key is configured
        if ($this->shouldUseAi() && ! empty($textToParse)) {
            $aiResult = $this->parseWithAi($textToParse);
            if ($aiResult !== null) {
                return $aiResult;
            }
        }

        // Fallback to pattern-based heuristic extractor
        return $this->extractHeuristically($textToParse, $candidate);
    }

    /**
     * Persist parsed CV data into candidates and related tables in a transaction.
     *
     * @param  array{
     *     personal_info?: array{name?: ?string, email?: ?string, phone?: ?string, age?: ?int, location?: ?string},
     *     educations?: array<int, array{degree: string, major?: ?string, institution: string}>,
     *     experiences?: array<int, array{company?: ?string, position?: ?string, start_date?: ?string, end_date?: ?string}>,
     *     skills?: array<int, array{name: string, year_experience?: int}|string>
     * }  $parsedData
     */
    public function saveParsedDataToCandidate(Candidates $candidate, array $parsedData): void
    {
        DB::transaction(function () use ($candidate, $parsedData) {
            // 1. Update personal info if present in parsed data
            $personal = $parsedData['personal_info'] ?? [];
            $candidateUpdates = [];

            if (! empty($personal['email'])) {
                $candidateUpdates['email'] = $personal['email'];
            }
            if (! empty($personal['phone'])) {
                $candidateUpdates['phone'] = $personal['phone'];
            }
            if (! empty($personal['age'])) {
                $candidateUpdates['age'] = (int) $personal['age'];
            }
            if (! empty($personal['location'])) {
                $candidateUpdates['location'] = $personal['location'];
            }
            if (! empty($personal['name']) && (empty($candidate->name) || in_array(strtolower($candidate->name), ['new candidate', 'candidate']))) {
                $candidateUpdates['name'] = $personal['name'];
            }

            if (! empty($candidateUpdates)) {
                $candidate->update($candidateUpdates);
            }

            // 2. Sync educations
            if (! empty($parsedData['educations'])) {
                $candidate->educations()->delete();
                foreach ($parsedData['educations'] as $edu) {
                    $institution = trim($edu['institution'] ?? '');
                    if ($institution === '') {
                        continue;
                    }

                    $candidate->educations()->create([
                        'degree' => $edu['degree'] ?? 'S1',
                        'major' => ! empty($edu['major']) ? trim($edu['major']) : null,
                        'institution' => $institution,
                    ]);
                }
            }

            // 3. Sync experiences
            if (! empty($parsedData['experiences'])) {
                $candidate->experiences()->delete();
                foreach ($parsedData['experiences'] as $exp) {
                    $company = ! empty($exp['company']) ? trim($exp['company']) : null;
                    $position = ! empty($exp['position']) ? trim($exp['position']) : null;

                    if ($company === null && $position === null) {
                        continue;
                    }

                    $candidate->experiences()->create([
                        'company' => $company,
                        'position' => $position,
                        'start_date' => $exp['start_date'] ?? null,
                        'end_date' => $exp['end_date'] ?? null,
                    ]);
                }
            }

            // 4. Sync skills
            if (! empty($parsedData['skills'])) {
                foreach ($parsedData['skills'] as $skillItem) {
                    $skillName = is_array($skillItem) ? ($skillItem['name'] ?? '') : (string) $skillItem;
                    $skillName = trim($skillName);

                    if ($skillName === '') {
                        continue;
                    }

                    $yearExp = is_array($skillItem) ? (int) ($skillItem['year_experience'] ?? 1) : 1;

                    $skillModel = Skills::firstOrCreate(['name' => $skillName]);

                    CandidateSkills::updateOrCreate(
                        [
                            'candidate_id' => $candidate->id,
                            'skill_id' => $skillModel->id,
                        ],
                        [
                            'year_experience' => max(1, $yearExp),
                        ]
                    );
                }
            }
        });
    }

    /**
     * Parse text/file from application candidate documents and attach matched skills.
     * Maintained for backwards compatibility.
     *
     * @return array<int, string> List of matched skill names
     */
    public function parseAndExtractSkills(Applications $application, ?string $rawText = null): array
    {
        $candidate = $application->candidate;

        if (! $candidate) {
            return [];
        }

        $parsedData = $this->parseAllCandidateData($candidate, $rawText);
        $this->saveParsedDataToCandidate($candidate, $parsedData);

        return array_column($parsedData['skills'] ?? [], 'name');
    }

    /**
     * Extract raw text from candidate documents or attributes.
     */
    public function extractRawText(Candidates $candidate, ?string $rawText = null): string
    {
        if (! empty($rawText)) {
            return $rawText;
        }

        $cvDoc = CandidateDocuments::where('candidate_id', $candidate->id)
            ->where(function ($query) {
                $query->where('type', 'cv')
                    ->orWhere('type', 'CV');
            })
            ->first();

        if (! $cvDoc) {
            $cvDoc = CandidateDocuments::where('candidate_id', $candidate->id)->first();
        }

        if ($cvDoc && $cvDoc->file_path) {
            $extracted = $this->extractTextFromDocument($cvDoc);
            if (! empty(trim($extracted))) {
                return $extracted;
            }

            Log::info('CvParserService: CV document yielded empty text, falling back to candidate metadata.', [
                'candidate_id' => $candidate->id,
                'file_path' => $cvDoc->file_path,
            ]);
        }

        return implode(' ', array_filter([
            $candidate->name,
            $candidate->location,
            $candidate->email,
            $candidate->phone,
        ]));
    }

    /**
     * Heuristic extractor for personal info, education, experience, and skills.
     *
     * @return array{
     *     personal_info: array{name: ?string, email: ?string, phone: ?string, age: ?int, location: ?string},
     *     educations: array<int, array{degree: string, major: ?string, institution: string}>,
     *     experiences: array<int, array{company: ?string, position: ?string, start_date: ?string, end_date: ?string}>,
     *     skills: array<int, array{name: string, year_experience: int}>
     * }
     */
    public function extractHeuristically(string $text, Candidates $candidate): array
    {
        return [
            'personal_info' => $this->parsePersonalInfo($text, $candidate),
            'educations' => $this->parseEducations($text),
            'experiences' => $this->parseExperiences($text),
            'skills' => $this->parseSkills($text),
        ];
    }

    /**
     * Parse personal details: name, email, phone, age, location.
     *
     * @return array{name: ?string, email: ?string, phone: ?string, age: ?int, location: ?string}
     */
    public function parsePersonalInfo(string $text, Candidates $candidate): array
    {
        // 1. Email
        $email = null;
        if (preg_match('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/', $text, $matches)) {
            $email = strtolower(trim($matches[0]));
        }

        // 2. Phone — supports +62, 08xx, area codes with parentheses, various separators
        $phone = null;
        $phonePatterns = [
            '/(?:\+?62|0)8[0-9]{1,2}[\-.\s]?[0-9]{3,4}[\-.\s]?[0-9]{3,5}/',
            '/(?:\+?62|0)[2-9][0-9]{1,3}[\-.\s]?[0-9]{3,4}[\-.\s]?[0-9]{3,5}/',
            '/\(0[0-9]{2,4}\)\s*[0-9]{3,4}[\-.\s]?[0-9]{3,6}/',
        ];
        foreach ($phonePatterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $phone = preg_replace('/[^\d+]/', '', $matches[0]);
                // Normalise 08xx → +6208xx is wrong; keep as-is or strip leading zero
                break;
            }
        }

        // 3. Age — explicit keywords first, then birth-year derivation
        $age = null;
        if (preg_match('/(?:usia|umur|age)\s*[:=]?\s*(\d{2})\s*(?:tahun|thn|years?|yo)?/i', $text, $matches)) {
            $age = (int) $matches[1];
        } elseif (preg_match('/(?:ttl|tgl\.?\s*lahir|tanggal\s+lahir|date\s+of\s+birth|dob|lahir|birth)\s*[:=,]?\s*.+?((?:19|20)\d{2})/i', $text, $matches)) {
            $birthYear = (int) $matches[1];
            $calcAge = (int) date('Y') - $birthYear;
            if ($calcAge >= 17 && $calcAge <= 75) {
                $age = $calcAge;
            }
        } elseif (preg_match('/\b(\d{2})\s*(?:tahun|thn|years\s*old)\b/i', $text, $matches)) {
            $detectedAge = (int) $matches[1];
            // Avoid picking up experience duration (e.g. "10 tahun pengalaman" before a non-exp context)
            $fullMatch = $matches[0];
            $pos = strpos($text, $fullMatch);
            $contextBefore = $pos > 0 ? substr($text, max(0, $pos - 40), 40) : '';
            if ($detectedAge >= 17 && $detectedAge <= 75 && ! preg_match('/pengalaman|experience|kerja|bekerja/i', $contextBefore)) {
                $age = $detectedAge;
            }
        }

        // 4. Location / Domisili — label-first, then city list
        $location = null;
        if (preg_match('/(?:domisili|alamat|lokasi|location|address|tinggal\s+di)\s*[:=]?\s*([^\r\n,]{3,60})/i', $text, $matches)) {
            $location = trim($matches[1]);
        }

        if (! $location) {
            $cities = [
                // DKI Jakarta
                'Jakarta Selatan', 'Jakarta Barat', 'Jakarta Pusat', 'Jakarta Timur', 'Jakarta Utara', 'DKI Jakarta', 'Jakarta',
                // Jawa Barat & Banten
                'Tangerang Selatan', 'Tangerang', 'Bekasi', 'Depok', 'Bogor', 'Bandung', 'Cimahi', 'Sukabumi',
                'Cirebon', 'Tasikmalaya', 'Karawang', 'Serang', 'Cilegon', 'Lebak', 'Pandeglang',
                // Jawa Tengah & DI Yogyakarta
                'Semarang', 'Yogyakarta', 'Solo', 'Surakarta', 'Magelang', 'Purwokerto', 'Salatiga', 'Tegal', 'Pekalongan',
                // Jawa Timur
                'Surabaya', 'Malang', 'Sidoarjo', 'Gresik', 'Mojokerto', 'Kediri', 'Madiun', 'Jember', 'Blitar', 'Pasuruan',
                // Sumatera
                'Medan', 'Pekanbaru', 'Padang', 'Batam', 'Palembang', 'Lampung', 'Bandar Lampung', 'Banda Aceh',
                'Jambi', 'Bengkulu', 'Pangkalpinang', 'Tanjungpinang',
                // Kalimantan
                'Balikpapan', 'Samarinda', 'Banjarmasin', 'Pontianak', 'Palangkaraya',
                // Sulawesi
                'Makassar', 'Manado', 'Palu', 'Kendari', 'Gorontalo', 'Mamuju',
                // Bali & Nusa Tenggara
                'Bali', 'Denpasar', 'Mataram', 'Kupang',
                // Maluku & Papua
                'Ambon', 'Jayapura', 'Sorong', 'Ternate',
            ];

            foreach ($cities as $city) {
                if (preg_match('/\b'.preg_quote($city, '/').'\b/i', $text)) {
                    $location = $city;
                    break;
                }
            }
        }

        // 5. Name — scan first 15 non-empty lines; support hyphen, apostrophe, dots (S.Kom, dr.)
        $name = $candidate->name;
        if (empty($name) || in_array(strtolower($name), ['new candidate', 'candidate'])) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
            foreach (array_slice($lines, 0, 15) as $line) {
                // Allow letters, spaces, dots, commas, hyphens, apostrophes, accented chars
                if (preg_match("/^[a-zA-ZÀ-ÿ\s\.\,'\-]{3,60}$/u", $line)
                    && ! preg_match('/(?:curriculum|vitae|resume|biodata|profil|profile|pengalaman|pendidikan|contact|kontak|email|phone|telepon|linkedin|github|website|address|alamat|skill|keahlian)/i', $line)
                    && ! preg_match('/^\s*[@\d]/', $line)
                ) {
                    $words = preg_split('/\s+/', trim($line));
                    if (count($words) >= 2 && count($words) <= 6) {
                        $name = $line;
                        break;
                    }
                }
            }
        }

        return [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'age' => $age,
            'location' => $location,
        ];
    }

    /**
     * Parse educations from CV text.
     * Scopes parsing to the PENDIDIKAN section when detectable, to minimise false positives.
     *
     * @return array<int, array{degree: string, major: ?string, institution: string}>
     */
    public function parseEducations(string $text): array
    {
        $educations = [];

        $degreeMap = [
            'S3' => '/\b(S3|Doktoral|Doktor|Ph\.?D|Doctor)\b/i',
            'S2' => '/\b(S2|Magister|Master|M\.Sc|M\.Kom|MBA|M\.H|M\.Ag|M\.Pd|M\.Si|M\.Eng|M\.T)\b/i',
            'S1' => '/\b(S1|Sarjana|Bachelor|S\.Kom|S\.T(?!\w)|S\.E(?!\w)|S\.Si|S\.Pd|S\.H(?!\w)|S\.Sos|S\.Psi|S\.Farm|S\.Gz|S\.IP|S\.Mn|B\.Sc|B\.Eng)\b/i',
            'D4' => '/\b(D4|Diploma\s*4|DIV|D-?IV)\b/i',
            'D3' => '/\b(D3|Diploma\s*3|DIII|D-?III|Ahli\s*Madya|A\.Md)\b/i',
            'D2' => '/\b(D2|Diploma\s*2|DII|D-?II)\b/i',
            'D1' => '/\b(D1|Diploma\s*1|DI(?!\w)|D-?I)\b/i',
            'SMA/SMK' => '/\b(SMA|SMK|SLTA|Aliyah|High\s*School|Sekolah\s*Menengah\s*Atas|Sekolah\s*Menengah\s*Kejuruan)\b/i',
        ];

        $majorPattern = '/(?:Jurusan|Program\s*Studi|Prodi|Fakultas|Major|Dept\.?|Department)[:\s]+([A-Za-z][A-Za-z\s]{1,50})'
            .'|(?:Teknik\s+Informatika|Teknik\s+Komputer|Teknik\s+Elektro|Teknik\s+Industri|Teknik\s+Sipil|Teknik\s+Mesin'
            .'|Sistem\s+Informasi|Ilmu\s+Komputer|Rekayasa\s+Perangkat\s+Lunak'
            .'|Manajemen\s+Informatika|Manajemen\s+Bisnis|Manajemen\s+Keuangan|Manajemen\s+SDM|Manajemen\s+Pemasaran'
            .'|Ilmu\s+Komunikasi|Ilmu\s+Keperawatan|Ilmu\s+Hukum'
            .'|Desain\s+Komunikasi\s+Visual|Desain\s+Grafis|Desain\s+Produk'
            .'|Hubungan\s+Internasional|Perencanaan\s+Wilayah'
            .'|Computer\s+Science|Information\s+Systems|Software\s+Engineering|Information\s+Technology'
            .'|Business\s+Administration|Data\s+Science|Artificial\s+Intelligence'
            .'|Akuntansi|Psikologi|Kedokteran|Farmasi|Gizi|Agribisnis|Agroteknologi|Kehutanan'
            .'|Arsitektur|Matematika|Fisika|Biologi|Kimia|Sastra\s+Inggris'
            .'|Manajemen\b|Hukum\b'
            .')/i';

        $institutionPrefixPattern = '(?:Universitas|Institut(?!\s+Pertanian\s+Bogor|\s+Teknologi\s+Bandung|\s+Teknologi\s+Sepuluh)|Politeknik|Sekolah\s+Tinggi|STMIK|STIE|STIA|STT\b|STKIP|STIMIK|Akademi|University\b|College\b)';
        $institutionAbbrevPattern = '(?:UGM|UI(?=\b)|ITB|ITS|IPB|UNPAD|UNDIP|UNAIR|UNS\b|UB\b|UPI|UNY|UNJ|UNSRI|UNHAS|UNEJ|UNLAM|UNRAM|UNTAD|USU\b|UNAND|UNIKA|BINUS|UBAYA|UAJY|UMY|UNISBA|UNMER|UNIKAL|UNDANA|UHAMKA|UAI|UIN|IAIN|STAIN|SMAN|SMKN)';
        $institutionSuffixPattern = '(?<![Pp][Tt]\.\s)(?<![Pp][Tt]\s)(?<![Cc][Vv]\.\s)(?<![Cc][Vv]\s)(?<!\bat\s)(?<!\bdi\s)[A-Z][a-zA-Z\s\.]{2,40}\s+(?:University|Institute|College)\b';

        $institutionFullPattern = '/(?:'
            .$institutionPrefixPattern.'\s+[A-Za-z][A-Za-z0-9\s\.\-]{1,50}'
            .'|'.$institutionAbbrevPattern
            .'|'.$institutionSuffixPattern
            .')/u';

        // Guard against matching lines that belong to experience sections.
        $experienceLinePattern = '/(?:PT\.?\s|CV\.?\s|Tbk|Ltd|Corp|Inc\b)|(?:\d{4}\s*[-–]\s*\d{4}|\d{4}\s*[-–]\s*(?:sekarang|present|current))/i';

        $educationText = $this->extractSection($text, [
            'PENDIDIKAN', 'RIWAYAT PENDIDIKAN', 'LATAR BELAKANG PENDIDIKAN',
            'EDUCATION', 'EDUCATIONAL BACKGROUND', 'ACADEMIC BACKGROUND',
        ]);

        $parseSource = ! empty(trim($educationText)) ? $educationText : $text;
        $lines = explode("\n", $parseSource);
        $totalLines = count($lines);

        for ($i = 0; $i < $totalLines; $i++) {
            $line = trim($lines[$i]);

            if (empty($line) || preg_match($experienceLinePattern, $line) || ! preg_match($institutionFullPattern, $line, $instMatch)) {
                continue;
            }

            $institution = trim(preg_split('/[,|\-–—(]/', $instMatch[0])[0]);

            if (strlen($institution) < 3) {
                continue;
            }

            if (strtoupper($institution) === $institution && strlen($institution) > 4) {
                $institution = ucwords(strtolower($institution));
            }

            $contextLines = [];
            for ($j = max(0, $i - 3); $j <= min($totalLines - 1, $i + 3); $j++) {
                $contextLines[] = $lines[$j];
            }
            $contextBlock = implode(' ', $contextLines);

            $detectedDegree = null;
            foreach ($degreeMap as $degKey => $degRegex) {
                if (preg_match($degRegex, $contextBlock)) {
                    $detectedDegree = $degKey;
                    break;
                }
            }

            if ($detectedDegree === null) {
                $hasEduSignal = preg_match('/\b(IPK|GPA|lulus|angkatan|semester|skripsi|thesis|wisuda|ijazah|gelar)\b/i', $contextBlock);
                $detectedDegree = $hasEduSignal ? 'S1' : null;
            }

            if ($detectedDegree === null) {
                continue;
            }

            $detectedMajor = null;
            if (preg_match($majorPattern, $contextBlock, $majorMatch)) {
                $raw = trim(! empty($majorMatch[1]) ? $majorMatch[1] : $majorMatch[0]);
                $raw = preg_replace('/\s+\d[\d\s]*$/', '', $raw);
                $detectedMajor = trim(rtrim($raw, ' ,;:|-–'));

                if (strlen($detectedMajor) >= 2) {
                    $detectedMajor = ucwords(strtolower($detectedMajor));
                } else {
                    $detectedMajor = null;
                }
            }

            $eduKey = strtolower($institution.'_'.$detectedDegree);
            if (! isset($educations[$eduKey])) {
                $educations[$eduKey] = [
                    'degree' => $detectedDegree,
                    'major' => $detectedMajor,
                    'institution' => $institution,
                ];
            }
        }

        return array_values($educations);
    }

    /**
     * Extract the text belonging to a named CV section (e.g. PENDIDIKAN, KEAHLIAN).
     * Returns the content between the matched section header and the next recognised section header.
     *
     * @param  array<int, string>  $headerKeywords
     */
    protected function extractSection(string $text, array $headerKeywords): string
    {
        // Build a pattern that matches any of the given keywords on their own line (as a section header)
        $keywordsPattern = implode('|', array_map('preg_quote', $headerKeywords));
        $sectionHeaderPattern = '/^[ \t]*(?:'.$keywordsPattern.')[ \t]*:?[ \t]*$/im';

        if (! preg_match($sectionHeaderPattern, $text, $headerMatch, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $headerEnd = $headerMatch[0][1] + strlen($headerMatch[0][0]);

        // Known section headers that mark the end of a section
        $allHeaders = [
            'PENDIDIKAN', 'RIWAYAT PENDIDIKAN', 'LATAR BELAKANG PENDIDIKAN',
            'EDUCATION', 'EDUCATIONAL BACKGROUND', 'ACADEMIC BACKGROUND',
            'PENGALAMAN', 'PENGALAMAN KERJA', 'RIWAYAT PEKERJAAN',
            'EXPERIENCE', 'WORK EXPERIENCE', 'EMPLOYMENT HISTORY',
            'KEAHLIAN', 'KETERAMPILAN', 'KEMAMPUAN', 'KOMPETENSI', 'SKILLS', 'SKILL',
            'SERTIFIKASI', 'SERTIFIKAT', 'CERTIFICATION', 'CERTIFICATIONS',
            'ORGANISASI', 'AKTIVITAS', 'ACTIVITIES', 'HOBI', 'HOBBY',
            'PROYEK', 'PROJECT', 'PROJECTS', 'REFERENSI', 'REFERENCE',
            'PROFIL', 'TENTANG SAYA', 'RINGKASAN', 'SUMMARY', 'OBJECTIVE', 'PROFILE',
        ];

        $nextHeaderPattern = '/^[ \t]*(?:'.implode('|', array_map('preg_quote', $allHeaders)).')[ \t]*:?[ \t]*$/im';

        $remaining = substr($text, $headerEnd);

        if (preg_match($nextHeaderPattern, $remaining, $nextMatch, PREG_OFFSET_CAPTURE)) {
            return substr($remaining, 0, $nextMatch[0][1]);
        }

        return $remaining;
    }

    /**
     * Parse experiences from CV text.
     *
     * @return array<int, array{company: ?string, position: ?string, start_date: ?string, end_date: ?string}>
     */
    public function parseExperiences(string $text): array
    {
        $experiences = [];

        $monthsEn = 'Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?';
        $monthsId = 'Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember|Jan|Feb|Mar|Apr|Jun|Jul|Agu|Sep|Okt|Nov|Des';
        $months = $monthsEn.'|'.$monthsId;

        $dateRegex = '/(?P<start>'
            .'(?:(?:'.$months.')\.?\s*\d{4}'
            .'|\d{1,2}[\/\-]\d{4}'
            .'|\d{4}-\d{2}'
            .'|\b(?:19|20)\d{2}\b'
            .'))'
            .'\s*(?:[-–—\/]|s\/d|sampai|to|until)\s*'
            .'(?P<end>'
            .'(?:(?:'.$months.')\.?\s*\d{4}'
            .'|\d{1,2}[\/\-]\d{4}'
            .'|\d{4}-\d{2}'
            .'|\b(?:19|20)\d{2}\b'
            .'|Sekarang|Present|Current|Saat\s*ini|Now'
            .'))/ix';

        $companyPrefixPattern = '(?:PT\.?\s+|CV\.?\s+|Yayasan\s+|Koperasi\s+|Bank\s+|BUMN\s+|Dinas\s+|Kementerian\s+|Badan\s+|Lembaga\s+)';
        $companyPattern = '/(?:'.$companyPrefixPattern.'[A-Za-z0-9][A-Za-z0-9\s\.\-,&]{1,50}'
            .'|(?:\bat\s|\bdi\s|\bpada\s|\bin\s)([A-Z][A-Za-z0-9\s\.\-&]{2,50}?)\s*(?=\n|,|\||–|-|$)'
            .'|(?:Gojek|Tokopedia|Shopee|Traveloka|Bukalapak|Grab|OVO|Tiket|Blibli|Lazada|Zalora'
            .'|Pertamina|PLN|Telkom|BRI|BNI|Mandiri|BCA|CIMB|Danamon|Astra|Unilever|Indofood'
            .'|Mayora|Kalbe|Kimia\s+Farma|Danpac)(?:\s+[A-Za-z0-9\s]{0,30})?'
            .')/i';

        $positionKeywords = [
            'Backend Developer', 'Frontend Developer', 'Fullstack Developer', 'Full Stack Developer',
            'Software Engineer', 'Web Developer', 'Mobile Developer', 'Android Developer', 'iOS Developer',
            'DevOps Engineer', 'Data Analyst', 'Data Scientist', 'Data Engineer', 'Machine Learning Engineer',
            'UI/UX Designer', 'UI Designer', 'UX Designer', 'Product Manager', 'Project Manager',
            'QA Engineer', 'Quality Assurance', 'System Administrator', 'Network Engineer',
            'Technical Lead', 'Tech Lead', 'Engineering Manager', 'CTO', 'CEO', 'COO', 'CFO',
            'Scrum Master', 'Business Analyst', 'Cloud Engineer', 'Security Engineer',
            'Database Administrator', 'DBA', 'IT Support', 'Help Desk',
            'Analis Data', 'Pengembang Perangkat Lunak', 'Pengembang Web', 'Pengembang Mobile',
            'Manajer Proyek', 'Manajer Produk', 'Manajer IT', 'Kepala Divisi', 'Kepala Bagian',
            'Staf IT', 'Staff IT', 'Staf Teknis', 'Teknisi', 'Administrator Sistem',
            'Konsultan IT', 'Konsultan', 'Freelance', 'Magang', 'Intern', 'Internship',
            'Supervisor', 'Koordinator', 'Asisten Manajer', 'General Manager', 'Direktur',
            'Developer', 'Engineer', 'Programmer', 'Designer', 'Manager', 'Specialist',
            'Staff', 'Officer', 'Analyst', 'Consultant', 'Coordinator', 'Supervisor',
        ];

        $lines = explode("\n", $text);
        $totalLines = count($lines);
        $seenKeys = [];

        for ($i = 0; $i < $totalLines; $i++) {
            $line = trim($lines[$i]);
            if (empty($line)) {
                continue;
            }

            if (preg_match($dateRegex, $line, $dateMatch)) {
                $startDate = trim($dateMatch['start']);
                $endDate = trim($dateMatch['end']);

                $contextParts = [];
                for ($j = max(0, $i - 2); $j <= min($totalLines - 1, $i + 2); $j++) {
                    $contextParts[] = $lines[$j];
                }
                $contextBlock = implode(' ', $contextParts);

                $company = null;
                if (preg_match($companyPattern, $contextBlock, $compMatch)) {
                    $rawCompany = trim($compMatch[0]);
                    $rawCompany = preg_replace('/^(?:\bat\b|\bdi\b|\bpada\b|\bin\b)\s+/i', '', $rawCompany);

                    if (strtoupper($rawCompany) === $rawCompany && strlen($rawCompany) > 3) {
                        $company = ucwords(strtolower($rawCompany));
                    } else {
                        $company = $rawCompany;
                    }
                }

                $position = null;
                $positionMatchLen = 0;
                foreach ($positionKeywords as $role) {
                    if (stripos($contextBlock, $role) !== false && strlen($role) > $positionMatchLen) {
                        $position = ucwords(strtolower($role));
                        $positionMatchLen = strlen($role);
                    }
                }

                if ($company || $position) {
                    $dedupeKey = strtolower(($company ?? '').'|'.($position ?? '').'|'.$startDate);
                    if (! isset($seenKeys[$dedupeKey])) {
                        $seenKeys[$dedupeKey] = true;
                        $experiences[] = [
                            'company' => $company,
                            'position' => $position,
                            'start_date' => $startDate,
                            'end_date' => $endDate,
                        ];
                    }
                }
            }
        }

        if (empty($experiences)) {
            if (preg_match_all('/(?:PT\.?|CV\.?)\s+[A-Za-z0-9][A-Za-z0-9\s\.\-]{1,40}/i', $text, $compMatches)) {
                foreach (array_unique(array_slice($compMatches[0], 0, 3)) as $comp) {
                    $cleanComp = trim($comp);
                    if (strtoupper($cleanComp) === $cleanComp && strlen($cleanComp) > 3) {
                        $cleanComp = ucwords(strtolower($cleanComp));
                    }
                    $experiences[] = [
                        'company' => $cleanComp,
                        'position' => null,
                        'start_date' => null,
                        'end_date' => null,
                    ];
                }
            }
        }

        return $experiences;
    }

    /**
     * Parse skills with estimated experience years from text.
     *
     * @return array<int, array{name: string, year_experience: int}>
     */
    public function parseSkills(string $text): array
    {
        $allSkills = Skills::select('id', 'name')->get();
        $matchedSkills = [];

        foreach ($allSkills as $skill) {
            $skillName = $skill->name;
            $escaped = preg_quote($skillName, '/');

            if (preg_match('/[\+\#\.\@]$/', $skillName)) {
                $pattern = '/(?<![A-Za-z0-9])'.$escaped.'(?![A-Za-z0-9])/i';
            } else {
                $pattern = '/\b'.$escaped.'\b/i';
            }

            if (! @preg_match($pattern, $text)) {
                continue;
            }

            $years = 1;
            $expPattern = '/(?:'.$escaped.'[^\.\n]{0,60}?(\d+)\s*(?:tahun|thn|years?|yr)'
                .'|(\d+)\s*(?:tahun|thn|years?|yr)[^\.\n]{0,60}?'.$escaped.')/i';

            if (@preg_match($expPattern, $text, $expMatch)) {
                $foundYears = (int) (! empty($expMatch[1]) ? $expMatch[1] : $expMatch[2]);
                if ($foundYears >= 1 && $foundYears <= 30) {
                    $years = $foundYears;
                }
            }

            $matchedSkills[] = [
                'name' => $skillName,
                'year_experience' => $years,
            ];
        }

        $skillsSection = $this->extractSection($text, [
            'KEAHLIAN', 'KETERAMPILAN', 'KEMAMPUAN', 'KOMPETENSI', 'SKILLS', 'SKILL',
        ]);

        if (! empty(trim($skillsSection))) {
            $rawSkills = preg_split('/[\n,\•\-\*]/', $skillsSection);
            $existingSkillNames = array_map('strtolower', array_column($matchedSkills, 'name'));

            foreach ($rawSkills as $rawSkill) {
                $skill = trim(preg_replace('/[^\p{L}\p{N}\+\#\.\s]/u', '', $rawSkill));
                $wordCount = count(preg_split('/\s+/', trim($skill)));

                if (strlen($skill) >= 2 && strlen($skill) <= 40 && $wordCount <= 4) {
                    if (! preg_match('/\b(?:saya|memiliki|dapat|bisa|mampu|sangat|baik|dalam|dengan|dan|atau|pengalaman|tahun|bulan|bekerja|sebagai)\b/i', $skill)) {

                        $isDuplicate = false;
                        foreach ($existingSkillNames as $existingName) {
                            if (stripos($skill, $existingName) !== false || stripos($existingName, $skill) !== false) {
                                $isDuplicate = true;
                                break;
                            }
                        }

                        if (! $isDuplicate) {
                            $matchedSkills[] = [
                                'name' => ucwords(strtolower($skill)),
                                'year_experience' => 1,
                            ];
                            $existingSkillNames[] = strtolower($skill);
                        }
                    }
                }
            }
        }

        return $matchedSkills;
    }

    /**
     * Check if AI parser should be used (Gemini or OpenAI API key configured).
     */
    public function shouldUseAi(): bool
    {
        return ! empty(config('services.gemini.api_key')) || ! empty(config('services.openai.api_key'));
    }

    /**
     * Parse CV raw text using AI (Gemini or OpenAI API) into structured JSON schema.
     *
     * @return array{
     *     personal_info: array{name: ?string, email: ?string, phone: ?string, age: ?int, location: ?string},
     *     educations: array<int, array{degree: string, major: ?string, institution: string}>,
     *     experiences: array<int, array{company: ?string, position: ?string, start_date: ?string, end_date: ?string}>,
     *     skills: array<int, array{name: string, year_experience: int}>
     * }|null
     */
    public function parseWithAi(string $rawText): ?array
    {
        // Limit input to ~8000 chars to avoid oversized prompts (covers 2-3 page CV)
        if (strlen($rawText) > 8000) {
            $rawText = substr($rawText, 0, 8000);
        }

        $prompt = <<<PROMPT
You are an expert HR recruiter CV parser. Extract all relevant details from the candidate CV text below and output strict JSON only without markdown formatting.

Format schema:
{
  "personal_info": {
    "name": "Candidate Full Name",
    "email": "candidate@email.com",
    "phone": "081234567890",
    "age": 27,
    "location": "Jakarta"
  },
  "educations": [
    {
      "degree": "S1",
      "major": "Teknik Informatika",
      "institution": "Universitas Indonesia"
    }
  ],
  "experiences": [
    {
      "company": "PT Solusi Digital",
      "position": "Backend Developer",
      "start_date": "2021-01",
      "end_date": "2023-12"
    }
  ],
  "skills": [
    {
      "name": "PHP",
      "year_experience": 3
    }
  ]
}

CV Text:
{$rawText}
PROMPT;

        try {
            // Try Gemini first
            $geminiKey = config('services.gemini.api_key');
            if (! empty($geminiKey)) {
                $response = Http::timeout(15)
                    ->post("https://generativelanguage.googleapis.com/v1beta/models/gemini-3.6-flash:generateContent?key={$geminiKey}", [
                        'contents' => [
                            ['parts' => [['text' => $prompt]]],
                        ],
                        'generationConfig' => [
                            'responseMimeType' => 'application/json',
                        ],
                    ]);

                if ($response->successful()) {
                    $jsonText = $response->json('candidates.0.content.parts.0.text');
                    file_put_contents(storage_path('logs/gemini_response.log'), $jsonText.PHP_EOL, FILE_APPEND);

                    if (empty($jsonText)) {
                        Log::info('CvParserService: Gemini returned HTTP 200 but no text content.', [
                            'finish_reason' => $response->json('candidates.0.finishReason'),
                        ]);
                    } else {
                        $decoded = $this->decodeAiJson($jsonText);
                        if ($decoded !== null) {
                            return $decoded;
                        }
                    }
                } else {
                    Log::error('CvParserService: Gemini API Failed', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                }
            }

            // Try OpenAI
            $openaiKey = config('services.openai.api_key');
            if (! empty($openaiKey)) {
                $response = Http::timeout(15)
                    ->withToken($openaiKey)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model' => 'gpt-4o-mini',
                        'messages' => [
                            ['role' => 'system', 'content' => 'You are a JSON CV parser. Return strict JSON only, no markdown.'],
                            ['role' => 'user', 'content' => $prompt],
                        ],
                        'response_format' => ['type' => 'json_object'],
                    ]);

                if ($response->successful()) {
                    $jsonText = $response->json('choices.0.message.content');

                    if (empty($jsonText)) {
                        Log::info('CvParserService: OpenAI returned HTTP 200 but no message content.');
                    } else {
                        $decoded = $this->decodeAiJson($jsonText);
                        if ($decoded !== null) {
                            return $decoded;
                        }
                    }
                } else {
                    Log::error('CvParserService: OpenAI API Failed', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('CvParserService: AI Parsing failed, falling back to heuristic parser.', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Decode AI JSON response, stripping markdown fences if present, and validate schema.
     *
     * @return array<string, mixed>|null
     */
    protected function decodeAiJson(string $jsonText): ?array
    {
        // Strip markdown code fences (```json ... ``` or ``` ... ```)
        $jsonText = preg_replace('/^```(?:json)?\s*/i', '', trim($jsonText));
        $jsonText = preg_replace('/\s*```$/', '', $jsonText);

        $decoded = json_decode(trim($jsonText), true);

        if (! is_array($decoded) || ! isset($decoded['personal_info'])) {
            Log::info('CvParserService: AI response failed schema validation.', [
                'json_error' => json_last_error_msg(),
                'snippet' => substr($jsonText, 0, 200),
            ]);

            return null;
        }

        // Ensure required keys exist as arrays
        $decoded['educations'] = is_array($decoded['educations'] ?? null) ? $decoded['educations'] : [];
        $decoded['experiences'] = is_array($decoded['experiences'] ?? null) ? $decoded['experiences'] : [];
        $decoded['skills'] = is_array($decoded['skills'] ?? null) ? $decoded['skills'] : [];

        return $decoded;
    }

    /**
     * Extract plain text from a CandidateDocuments record.
     * Supports PDF, DOCX, DOC, and TXT based on file extension.
     */
    public function extractTextFromDocument(CandidateDocuments $document): string
    {
        $disk = Storage::disk('local')->exists($document->file_path) ? 'local' : (Storage::disk('public')->exists($document->file_path) ? 'public' : null);

        if (! $disk) {
            return '';
        }

        $extension = strtolower(pathinfo($document->filename ?? $document->file_path, PATHINFO_EXTENSION));
        $absolutePath = Storage::disk($disk)->path($document->file_path);

        return match ($extension) {
            'pdf' => $this->extractFromPdf($absolutePath),
            'docx', 'doc' => $this->extractFromWord($absolutePath),
            default => Storage::disk($disk)->get($document->file_path) ?? '',
        };
    }

    /**
     * Extract text from a PDF file using smalot/pdfparser (Pure PHP).
     */
    public function extractFromPdf(string $absolutePath): string
    {
        try {
            $parser = new PdfParser;
            $pdf = $parser->parseFile($absolutePath);

            return $pdf->getText();
        } catch (\Throwable $e) {
            Log::warning('CvParserService: PDF text extraction failed.', [
                'file' => $absolutePath,
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * Extract text from a DOC/DOCX file using phpoffice/phpword.
     * Traverses all sections, tables, headers, and footers to collect text with proper line breaks.
     */
    public function extractFromWord(string $absolutePath): string
    {
        try {
            $phpWord = WordIOFactory::load($absolutePath);
            $lines = [];

            foreach ($phpWord->getSections() as $section) {
                // Extract header text
                foreach ($section->getHeaders() as $header) {
                    $this->collectTextFromContainer($header, $lines);
                }

                // Extract body elements
                $this->collectTextFromContainer($section, $lines);

                // Extract footer text
                foreach ($section->getFooters() as $footer) {
                    $this->collectTextFromContainer($footer, $lines);
                }
            }

            return trim(implode("\n", array_filter($lines, fn ($l) => trim($l) !== '')));
        } catch (\Throwable $e) {
            Log::warning('CvParserService: DOCX text extraction failed.', [
                'file' => $absolutePath,
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * Recursively collect text from a PhpWord container (section, table row, cell, text run).
     *
     * @param  array<int, string>  $lines
     */
    protected function collectTextFromContainer(mixed $container, array &$lines): void
    {
        if (! method_exists($container, 'getElements')) {
            return;
        }

        foreach ($container->getElements() as $element) {
            if ($element instanceof Table) {
                // Traverse table → rows → cells → elements
                foreach ($element->getRows() as $row) {
                    foreach ($row->getCells() as $cell) {
                        $this->collectTextFromContainer($cell, $lines);
                    }
                }
            } elseif (method_exists($element, 'getText')) {
                $t = $element->getText();
                if (is_string($t) && trim($t) !== '') {
                    $lines[] = $t;
                }
            } elseif (method_exists($element, 'getElements')) {
                // TextRun or other container — recurse
                $this->collectTextFromContainer($element, $lines);
            }
        }
    }
}
