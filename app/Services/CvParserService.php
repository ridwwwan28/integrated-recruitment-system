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
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser as PdfParser;

class CvParserService
{
    /**
     * Membersihkan string dari byte UTF-8 invalid, surrogate pair UTF-16, dan karakter kontrol yang dapat memicu galat database.
     */
    public static function sanitizeUtf8(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        // Hapus surrogate pairs UTF-16 (U+D800 s.d. U+DFFF) pada level raw bytes (tanpa modifier /u PCRE2)
        $clean = (string) preg_replace('/\xED[\xA0-\xBF][\x80-\xBF]/', '', $text);

        // Hapus karakter kontrol non-printable selain tab (\x09), newline (\x0A), carriage return (\x0D)
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $clean);

        // Bersihkan dan normalisasi sequence UTF-8 yang tidak valid
        mb_substitute_character('none');
        $clean = mb_convert_encoding($clean, 'UTF-8', 'UTF-8');
        $clean = (string) iconv('UTF-8', 'UTF-8//IGNORE', $clean);

        return $clean;
    }

    /**
     * Mengekstrak seluruh data terstruktur kandidat dari teks/dokumen CV.
     * Mengembalikan array standar yang memuat personal_info, educations, experiences, dan skills.
     *
     * @return array{
     *     personal_info: array{name: ?string, email: ?string, phone: ?string, age: ?int, location: ?string},
     *     educations: array<int, array{degree: string, major: ?string, institution: string}>,
     *     experiences: array<int, array{company: ?string, position: ?string, start_date: ?string, end_date: ?string}>,
     *     skills: array<int, array{name: string, year_experience: int}>
     * }
     */
    public function parseAllCandidateData(Candidates $candidate, ?string $rawText = null, bool $forceHeuristic = false): array
    {
        $cvDoc = $this->getCandidateCvDocument($candidate);

        $docText = '';
        if ($rawText !== null) {
            $docText = $rawText;
        } elseif ($cvDoc && $cvDoc->file_path) {
            $docText = $this->extractTextFromDocument($cvDoc);
        }
        $docText = self::sanitizeUtf8($docText);
        $docText = str_replace(["\u{2013}", "\u{2014}", "\u{2212}"], '-', $docText);

        // Periksa lapisan teks berkas asli untuk mendeteksi PDF berbasis gambar atau Canva secara akurat
        $actualFileText = ($cvDoc && $cvDoc->file_path) ? $this->extractTextFromDocument($cvDoc) : $docText;

        // Coba parser AI terlebih dahulu jika API key terkonfigurasi dan tidak dipaksa ke heuristik
        if (! $forceHeuristic && $this->shouldUseAi()) {
            // Untuk PDF pindaian, gambar, atau Canva dengan lapisan teks kosong atau di bawah 50 karakter, gunakan Gemini multimodal vision
            if ($cvDoc && mb_strlen(trim($actualFileText)) < 50 && $this->isMultimodalSupported($cvDoc)) {
                $multimodalResult = $this->parseDocumentMultimodal($cvDoc);
                if ($multimodalResult !== null) {
                    return $multimodalResult;
                }
            }

            if (! empty(trim($docText))) {
                $aiResult = $this->parseWithAi($docText);
                if ($aiResult !== null) {
                    return $aiResult;
                }
            }
        }

        // Jika teks dokumen kosong (misal PDF gambar/Canva dan AI gagal sementara), jaga metadata valid tanpa mem-parsing ulang nama kandidat sebagai isi CV
        if (trim($docText) === '') {
            $cleanExistingName = self::sanitizeCandidateName($candidate->name);
            $fallbackName = null;

            if (self::isPlaceholderCandidateName($candidate->name, $candidate->email)) {
                $fromFilename = $this->extractNameFromCvFilename($candidate);
                if ($fromFilename !== null && self::isValidHumanCandidateName($fromFilename)) {
                    $fallbackName = self::sanitizeCandidateName($fromFilename);
                }
            } elseif (self::isValidHumanCandidateName($cleanExistingName)) {
                $fallbackName = $cleanExistingName;
            }

            return [
                'personal_info' => [
                    'name' => $fallbackName,
                    'email' => $candidate->email ? self::sanitizeCandidateEmail($candidate->email) : null,
                    'phone' => ($candidate->phone && $candidate->phone !== '-') ? self::sanitizeUtf8($candidate->phone) : null,
                    'age' => $candidate->age ?: null,
                    'location' => ($candidate->location && $candidate->location !== '-') ? self::sanitizeUtf8($candidate->location) : null,
                ],
                'educations' => [],
                'experiences' => [],
                'skills' => [],
            ];
        }

        // Fallback ke ekstraktor heuristik berbasis pola regex
        return $this->extractHeuristically($docText, $candidate);
    }

    /**
     * Menyimpan data hasil parsing CV ke kandidat dan tabel relasi terkait dalam transaksi database.
     * Jika email hasil parsing sudah terdaftar pada kandidat lain, profil digabungkan otomatis (auto-merge)
     * agar tidak terbentuk duplikasi kandidat.
     *
     * @param  array{
     *     personal_info?: array{name?: ?string, email?: ?string, phone?: ?string, age?: ?int, location?: ?string},
     *     educations?: array<int, array{degree: string, major?: ?string, institution: string}>,
     *     experiences?: array<int, array{company?: ?string, position?: ?string, start_date?: ?string, end_date?: ?string}>,
     *     skills?: array<int, array{name: string, year_experience?: int}|string>
     * }  $parsedData
     */
    public function saveParsedDataToCandidate(Candidates $candidate, array $parsedData): Candidates
    {
        return DB::transaction(function () use ($candidate, $parsedData): Candidates {
            $personal = $parsedData['personal_info'] ?? [];

            $cleanEmail = '';
            if (! empty($personal['email'])) {
                $cleanEmail = self::sanitizeCandidateEmail((string) $personal['email']);
            }

            // Gabungkan otomatis apabila email dari CV ternyata sudah dimiliki kandidat lain
            if ($cleanEmail !== '' && $cleanEmail !== 'candidate@email.com') {
                $existingOwner = Candidates::where('id', '!=', $candidate->id)
                    ->whereRaw('LOWER(TRIM(email)) = ?', [$cleanEmail])
                    ->first();

                if ($existingOwner) {
                    $candidate = app(CandidateResolutionService::class)->mergeInto($candidate, $existingOwner);
                }
            }

            // Perbarui informasi pribadi jika tersedia pada data hasil parsing
            $candidateUpdates = [];

            if ($cleanEmail !== '' && $cleanEmail !== 'candidate@email.com') {
                $candidateUpdates['email'] = $cleanEmail;
            }
            if (! empty($personal['phone'])) {
                $candidateUpdates['phone'] = self::sanitizeUtf8($personal['phone']);
            }
            if (! empty($personal['age'])) {
                $candidateUpdates['age'] = (int) $personal['age'];
            }
            if (! empty($personal['location'])) {
                $candidateUpdates['location'] = self::sanitizeUtf8($personal['location']);
            }
            if (! empty($personal['name'])) {
                $cleanName = self::sanitizeCandidateName(self::sanitizeUtf8($personal['name']));
                if (self::isValidHumanCandidateName($cleanName)) {
                    $existingIsPlaceholder = self::isPlaceholderCandidateName($candidate->name, $candidate->email);
                    $nameSource = $personal['_name_source'] ?? 'ai';

                    // Jika nama kandidat dari email sudah valid dan parser hanya menebak dari nama file/fallback, pertahankan nama email
                    if ($existingIsPlaceholder || $nameSource !== 'filename') {
                        $candidateUpdates['name'] = $cleanName;
                    }
                }
            }

            if (! empty($candidateUpdates)) {
                $candidate->update($candidateUpdates);
            }

            // Sinkronisasi data pendidikan
            if (! empty($parsedData['educations'])) {
                $candidate->educations()->delete();
                foreach ($parsedData['educations'] as $edu) {
                    $institution = trim(self::sanitizeUtf8($edu['institution'] ?? ''));
                    if ($institution === '') {
                        continue;
                    }

                    $candidate->educations()->create([
                        'degree' => self::normalizeDegree($edu['degree'] ?? null),
                        'major' => ! empty($edu['major']) ? trim(self::sanitizeUtf8($edu['major'])) : null,
                        'institution' => $institution,
                    ]);
                }
            }

            // Sinkronisasi data pengalaman kerja
            if (! empty($parsedData['experiences'])) {
                $candidate->experiences()->delete();
                foreach ($parsedData['experiences'] as $exp) {
                    $company = ! empty($exp['company']) ? trim(self::sanitizeUtf8($exp['company'])) : null;
                    $position = ! empty($exp['position']) ? trim(self::sanitizeUtf8($exp['position'])) : null;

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

            // Sinkronisasi data keahlian
            if (! empty($parsedData['skills'])) {
                foreach ($parsedData['skills'] as $skillItem) {
                    $skillName = is_array($skillItem) ? ($skillItem['name'] ?? '') : (string) $skillItem;
                    $skillName = trim(self::sanitizeUtf8($skillName));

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

            return $candidate->fresh();
        });
    }

    /**
     * Mengekstrak teks/berkas dokumen pelamar dan menghubungkan keahlian yang cocok.
     * Dipertahankan untuk kompatibilitas ke belakang (backwards compatibility).
     *
     * @return array<int, string> Daftar nama keahlian yang cocok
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
     * Mengambil rekaman dokumen CV kandidat jika tersedia.
     */
    public function getCandidateCvDocument(Candidates $candidate): ?CandidateDocuments
    {
        $cvDoc = CandidateDocuments::where('candidate_id', $candidate->id)
            ->where(function ($query) {
                $query->where('type', 'cv')
                    ->orWhere('type', 'CV');
            })
            ->first();

        return $cvDoc ?: CandidateDocuments::where('candidate_id', $candidate->id)->first();
    }

    /**
     * Memeriksa apakah format dokumen didukung oleh parser multimodal AI vision.
     */
    public function isMultimodalSupported(CandidateDocuments $document): bool
    {
        $ext = strtolower(pathinfo($document->filename ?? $document->file_path, PATHINFO_EXTENSION));

        return in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp']);
    }

    /**
     * Mengekstrak teks mentah dari dokumen kandidat atau atribut kandidat.
     */
    public function extractRawText(Candidates $candidate, ?string $rawText = null): string
    {
        if (! empty($rawText)) {
            return $rawText;
        }

        $cvDoc = $this->getCandidateCvDocument($candidate);

        if ($cvDoc && $cvDoc->file_path) {
            $extracted = $this->extractTextFromDocument($cvDoc);
            if (! empty(trim($extracted))) {
                return $extracted;
            }

            Log::info('CvParserService: CV document yielded empty text, checking candidate metadata.', [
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
     * Ekstraktor heuristik untuk informasi pribadi, pendidikan, pengalaman, dan keahlian.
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
     * Mengekstrak rincian data pribadi: nama, email, nomor telepon, usia, dan lokasi domisili.
     *
     * @return array{name: ?string, email: ?string, phone: ?string, age: ?int, location: ?string}
     */
    public function parsePersonalInfo(string $text, Candidates $candidate): array
    {
        $text = self::sanitizeUtf8($text);

        // Ekstraksi alamat email
        $email = null;
        if (preg_match('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/', $text, $matches)) {
            $email = self::sanitizeCandidateEmail($matches[0]);
        }

        // Ekstraksi nomor telepon — mendukung format +62, 08xx, kode area dengan tanda kurung, dan berbagai pemisah
        $phone = null;
        $phonePatterns = [
            '/(?:\+?62|0)[\-.\s]?[2-9][0-9]{1,3}(?:[\-.\s]?[0-9]{2,5}){2,4}/',
            '/\(0[0-9]{2,4}\)\s*[0-9]{3,4}[\-.\s]?[0-9]{3,6}/',
        ];
        foreach ($phonePatterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $phone = preg_replace('/[^\d+]/', '', $matches[0]);
                break;
            }
        }

        // Ekstraksi usia — prioritaskan kata kunci eksplisit, lalu perhitungan berdasarkan tahun lahir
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
            // Cegah salah deteksi durasi pengalaman (misal: "10 tahun pengalaman" sebelum konteks non-pengalaman)
            $fullMatch = $matches[0];
            $pos = strpos($text, $fullMatch);
            $contextBefore = $pos > 0 ? substr($text, max(0, $pos - 40), 40) : '';
            if ($detectedAge >= 17 && $detectedAge <= 75 && ! preg_match('/pengalaman|experience|kerja|bekerja/i', $contextBefore)) {
                $age = $detectedAge;
            }
        }

        // Ekstraksi domisili / lokasi
        $location = null;

        $cities = [
            // DKI Jakarta
            'Jakarta Selatan',
            'Jakarta Barat',
            'Jakarta Pusat',
            'Jakarta Timur',
            'Jakarta Utara',
            'DKI Jakarta',
            'Jakarta',
            // Jawa Barat & Banten
            'Tangerang Selatan',
            'Tangerang',
            'Bekasi',
            'Depok',
            'Bogor',
            'Bandung',
            'Cimahi',
            'Sukabumi',
            'Cirebon',
            'Tasikmalaya',
            'Karawang',
            'Serang',
            'Cilegon',
            'Lebak',
            'Pandeglang',
            // Jawa Tengah & DI Yogyakarta
            'Semarang',
            'Yogyakarta',
            'Solo',
            'Surakarta',
            'Magelang',
            'Purwokerto',
            'Salatiga',
            'Tegal',
            'Pekalongan',
            // Jawa Timur
            'Surabaya',
            'Malang',
            'Sidoarjo',
            'Gresik',
            'Mojokerto',
            'Kediri',
            'Madiun',
            'Jember',
            'Blitar',
            'Pasuruan',
            // Sumatera
            'Medan',
            'Pekanbaru',
            'Padang',
            'Batam',
            'Palembang',
            'Lampung',
            'Bandar Lampung',
            'Banda Aceh',
            'Jambi',
            'Bengkulu',
            'Pangkalpinang',
            'Tanjungpinang',
            // Kalimantan
            'Balikpapan',
            'Samarinda',
            'Banjarmasin',
            'Pontianak',
            'Palangkaraya',
            // Sulawesi
            'Makassar',
            'Manado',
            'Palu',
            'Kendari',
            'Gorontalo',
            'Mamuju',
            // Bali & Nusa Tenggara
            'Bali',
            'Denpasar',
            'Mataram',
            'Kupang',
            // Maluku & Papua
            'Ambon',
            'Jayapura',
            'Sorong',
            'Ternate',
        ];

        // Prioritaskan label eksplisit: wajib didahului tanda titik dua atau di awal baris (misal: "Domisili: Jakarta Selatan")
        if (preg_match('/^[ \t]*(?:domisili|alamat|lokasi|location|address)\s*[:\-]?\s*([^\r\n,]{3,60})/im', $text, $matches)) {
            $location = trim($matches[1]);
        } elseif (preg_match('/\b(?:domisili|alamat|lokasi|location)\s*[:=]\s*([^\r\n,]{3,60})/i', $text, $matches)) {
            $location = trim($matches[1]);
        }

        // Periksa baris header kontak dengan karakter pemisah (| atau •) pada 10 baris pertama (misal: "Depok, West Java | 082161043237 | ...")
        if (! $location) {
            $rawLines = explode("\n", $text);
            $headerLines = array_slice($rawLines, 0, 10);
            foreach ($headerLines as $hLine) {
                $trimmedHLine = trim($hLine);
                if (empty($trimmedHLine) || preg_match('/(?:ttl|lahir|birth|pendidikan|pengalaman|experience|education|universitas|sekolah)/i', $trimmedHLine)) {
                    continue;
                }
                if (str_contains($trimmedHLine, '|') || str_contains($trimmedHLine, '•')) {
                    $segments = preg_split('/[|•]/u', $trimmedHLine);
                    if (is_array($segments)) {
                        foreach ($segments as $segment) {
                            $trimmedSegment = trim($segment);
                            foreach ($cities as $city) {
                                if (preg_match('/\b'.preg_quote($city, '/').'\b/i', $trimmedSegment) && strlen($trimmedSegment) <= 50) {
                                    $location = $trimmedSegment;
                                    break 3;
                                }
                            }
                        }
                    }
                }
            }
        }

        // Pindai keseluruhan teks untuk mencari nama kota jika belum ditemukan
        if (! $location) {
            foreach ($cities as $city) {
                if (preg_match('/\b'.preg_quote($city, '/').'\b/i', $text)) {
                    $location = $city;
                    break;
                }
            }
        }

        // Ekstraksi nama — pindai baris atas CV sebelum bagian isi; dukung nama 1 kata Indonesia serta gelar (S.Kom, dr.)
        $extractedName = null;
        $nameSource = 'existing';
        $sectionStopPattern = '/^(?:profil|profile|summary|ringkasan|tentang\s+saya|about\s+me|overview|objective|pengalaman(?:\s+(?:kerja|profesional))?|work\s+experiences?|riwayat(?:\s+pekerjaan)?|pendidikan|education|keahlian|skills?)\b/i';
        $singleWordNonNames = '/^(?:curriculum|vitae|resume|biodata|profil|profile|summary|ringkasan|pengalaman|pendidikan|keahlian|skills?|jakarta|bandung|bogor|bekasi|tangerang|depok|surabaya|semarang|medan|makassar|indonesia|telepon|phone|whatsapp|email|linkedin|github|portofolio|portfolio|lampiran|terlampir|hormat|salam|gender|agama|status|menikah|single|pria|wanita|karyawan|pelamar|mahasiswa)$/i';

        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        $nonEmptyIndex = 0;

        foreach (array_slice($lines, 0, 15) as $line) {
            // Hentikan pemindaian nama begitu memasuki bagian isi CV (setelah melewati minimal 1 baris header)
            if ($nonEmptyIndex > 0 && preg_match($sectionStopPattern, $line)) {
                break;
            }
            $nonEmptyIndex++;

            // Tolak potongan lanjutan kalimat yang diawali huruf kecil dan diakhiri tanda titik kalimat (misal "biaya pembelian.")
            if (preg_match('/^[a-zà-ÿ]/u', $line) && str_ends_with($line, '.')) {
                continue;
            }

            // Pisahkan kata CamelCase yang tergabung tanpa spasi dari PDF (misal: "SandhikaHamzah" -> "Sandhika Hamzah")
            $normalizedLine = trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $line));

            // Izinkan huruf, spasi, titik, koma, tanda hubung, petik tunggal, dan karakter beraksen
            if (
                preg_match("/^[a-zA-ZÀ-ÿ\s\.\,'\-]{3,60}$/u", $normalizedLine)
                && ! preg_match('/(?:curriculum|vitae|resume|biodata|profil|profile|pengalaman|pendidikan|contact|kontak|email|phone|telepon|linkedin|github|website|address|alamat|skill|keahlian)/i', $normalizedLine)
                && ! preg_match('/\b(?:halo|hello|dear|yth|kepada|selamat|terlampir|lampiran|berikut|hormat|lamaran|application|rekrutmen|recruitment|mohon|terima\s*kasih|regards|salam|subject|subjek)\b/i', $normalizedLine)
                && ! preg_match('/^\s*[@\d]/', $normalizedLine)
                && self::isValidHumanCandidateName($normalizedLine)
            ) {
                $words = preg_split('/\s+/', trim($normalizedLine)) ?: [];
                $wordCount = count($words);

                if ($wordCount >= 2 && $wordCount <= 6) {
                    $extractedName = $normalizedLine;
                    $nameSource = 'cv_text';
                    break;
                }

                // Dukung nama 1 kata khas Indonesia (misal "JUMIATI") pada 5 baris awal selama huruf kapital / Kapital Awal
                if (
                    $wordCount === 1
                    && $nonEmptyIndex <= 5
                    && preg_match("/^[\p{Lu}][\p{L}\']{2,29}$/u", $words[0])
                    && ! preg_match($singleWordNonNames, $words[0])
                ) {
                    $extractedName = $normalizedLine;
                    $nameSource = 'cv_text';
                    break;
                }
            }
        }

        $existingIsPlaceholder = $candidate ? self::isPlaceholderCandidateName($candidate->name, $candidate->email) : true;

        // Jika belum ditemukan dari teks baris dan nama awal masih placeholder/tidak valid, coba ekstraksi dari nama berkas CV
        if (empty($extractedName) && $candidate && $existingIsPlaceholder) {
            $fromFilename = $this->extractNameFromCvFilename($candidate);
            if ($fromFilename !== null) {
                $extractedName = $fromFilename;
                $nameSource = 'filename';
            }
        }

        if (! empty($extractedName)) {
            $name = $extractedName;
        } else {
            $name = ($candidate && self::isValidHumanCandidateName($candidate->name)) ? $candidate->name : '';
            $nameSource = 'existing';
        }

        return [
            'name' => self::sanitizeCandidateName($name),
            'email' => $email,
            'phone' => $phone,
            'age' => $age,
            'location' => $location,
            '_name_source' => $nameSource,
        ];
    }

    /**
     * Mengekstrak perkiraan nama kandidat dari nama berkas CV jika nama belum ditemukan dari teks dokumen.
     * Contoh: "4ia18-sandhika-hamzah-1794824271.pdf" -> "Sandhika Hamzah", "Muhamad Irfan Abdillah Compensation & Benefit Resume.pdf" -> "Muhamad Irfan Abdillah".
     */
    public function extractNameFromCvFilename(?Candidates $candidate): ?string
    {
        if (! $candidate) {
            return null;
        }

        $cvDoc = $this->getCandidateCvDocument($candidate);
        if (! $cvDoc || empty($cvDoc->filename)) {
            return null;
        }

        $filename = pathinfo($cvDoc->filename, PATHINFO_FILENAME);
        // Pecah berdasarkan pemisah umum (- _ . & spasi)
        $rawTokens = preg_split('/[_\-\.\s&]+/u', $filename, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($rawTokens)) {
            return null;
        }

        // Kata posisi/dokumen yang menandakan awal judul lowongan pada nama file Jobstreet/SEEK (misal "... Compensation & Benefit Resume.pdf")
        $stopOnJobOrDocToken = '/^(?:compensation|benefit|marketing|sales|finance|accounting|tax|purchasing|procurement|specialist|manager|supervisor|executive|officer|staff|intern|internship|admin|administrator|developer|engineer|programmer|designer|analyst|coordinator|representative|lead|leader|generalist|resume|cv|curriculum|vitae|lamaran|application)$/i';

        $nameWords = [];
        foreach ($rawTokens as $token) {
            $token = trim($token);

            // Berhenti begitu menjumpai judul lowongan atau kata penanda dokumen setelah nama terkumpul
            if (! empty($nameWords) && preg_match($stopOnJobOrDocToken, $token)) {
                break;
            }

            // Abaikan token yang mengandung angka atau karakter non-alfabet (misal: 4ia18, 2024, v2)
            if (preg_match('/\d/', $token) || ! preg_match('/^\p{L}+$/u', $token)) {
                continue;
            }

            // Abaikan kata generik dokumen di awal nama berkas (cv, resume, document, berkas, draft, file)
            if (preg_match('/^(?:cv|resume|doc|docx|pdf|draft|file|berkas|biodata|surat|lamaran|update|new|terbaru|revisi|final)$/i', $token)) {
                continue;
            }

            if (mb_strlen($token) >= 2) {
                // Hindari duplikasi kata identik berurutan (misal "jumiati jumiati" dari nama akun Jobstreet)
                $lastWord = end($nameWords);
                if ($lastWord === false || mb_strtolower($lastWord, 'UTF-8') !== mb_strtolower($token, 'UTF-8')) {
                    $nameWords[] = $token;
                }
            }
        }

        if (count($nameWords) >= 1 && count($nameWords) <= 5) {
            $candidateName = implode(' ', $nameWords);

            if (self::isValidHumanCandidateName($candidateName)) {
                return $candidateName;
            }
        }

        return null;
    }

    /**
     * Memvalidasi apakah string layak dianggap sebagai nama manusia (bukan kalimat, institusi, kota, atau judul posisi).
     */
    public static function isValidHumanCandidateName(?string $name): bool
    {
        $clean = trim(self::sanitizeUtf8((string) $name));
        if ($clean === '' || mb_strlen($clean) < 2 || mb_strlen($clean) > 65) {
            return false;
        }

        if (preg_match('/\d|[!?;:@\/\\\\()\[\]{}]/', $clean)) {
            return false;
        }

        // Tolak kata >= 3 huruf berakhiran titik kalimat (misal "Biaya Pembelian.", "Bogor. Jawa") sambil mengizinkan gelar umum
        if (preg_match('/\b(?!(?:dr|ir|hj|prof|sh|se|skm|kom|psi|sos|farm|hum|ked|eng|agr|pd|md)\b)[a-zA-ZÀ-ÿ]{3,}\.(?:\s|$)/i', $clean)) {
            return false;
        }

        $lower = mb_strtolower($clean, 'UTF-8');
        $placeholders = [
            'candidate full name', 'full name', 'name', 'nama',
            'new candidate', 'candidate', 'applicant', 'pelamar', 'unknown',
        ];
        if (in_array($lower, $placeholders, true)) {
            return false;
        }

        $invalidPattern = '/\b(?:'
            .'universitas|institut|politeknik|sekolah|akademi|stie|stmik|stia|stkip|madrasah|university|college|academy|sman|smkn|sma|smk'
            .'|pt|cv|tbk|ltd|inc|corp|yayasan|koperasi|himpunan|bem'
            .'|developer|engineer|programmer|coder|fullstack|frontend|backend|devops|designer|specialist|manager|lead|leader|officer|staff|intern|internship|analyst|administrator|admin|architect|consultant|executive|supervisor|assistant|representative|technician|operator|creator|writer|recruiter|generalist|freelance|freelancer'
            .'|compensation|benefit|purchasing|procurement|marketing|sales|finance|accounting|tax|payroll|hr|hrd|human\s+resources'
            .'|biaya|pembelian|operasional|operational|efficiency|organizational|manajemen|management|pengalaman|pendidikan|keahlian|curriculum|vitae|resume|biodata|ringkasan|profil|summary|profile|objective|overview|portfolio|portofolio'
            .'|jakarta|bandung|bogor|bekasi|tangerang|depok|surabaya|semarang|medan|makassar|yogyakarta|jawa|indonesia'
            .')\b/iu';

        return ! preg_match($invalidPattern, $clean);
    }

    /**
     * Memeriksa apakah nama kandidat masih berupa placeholder sementara atau potongan prefix email.
     */
    public static function isPlaceholderCandidateName(?string $name, ?string $email = null): bool
    {
        $clean = trim(self::sanitizeUtf8((string) $name));
        if (! self::isValidHumanCandidateName($clean)) {
            return true;
        }

        if ($email !== null && trim($email) !== '' && str_contains($email, '@')) {
            $localPart = mb_strtolower(explode('@', trim($email))[0], 'UTF-8');
            $nameLower = mb_strtolower($clean, 'UTF-8');

            if ($nameLower === $localPart) {
                return true;
            }
        }

        return false;
    }

    /**
     * Membersihkan nama kandidat dari tanda kutip pembungkus, garis miring, dan karakter spasi berlebih,
     * serta memformat setiap awal kata berhuruf kapital (Title Case).
     */
    public static function sanitizeCandidateName(?string $name): string
    {
        if (empty($name)) {
            return '';
        }

        $name = stripslashes($name);
        $name = (string) preg_replace('/^[\s"\'“”‘’`]+|[\s"\'“”‘’`]+$/u', '', $name);
        $name = trim($name);

        if ($name === '') {
            return '';
        }

        return mb_convert_case(mb_strtolower($name, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Membersihkan alamat email kandidat dan mengubah seluruh huruf menjadi huruf kecil (lowercase).
     */
    public static function sanitizeCandidateEmail(?string $email): string
    {
        if (empty($email)) {
            return '';
        }

        $clean = trim(self::sanitizeUtf8($email));

        if ($clean === '') {
            return '';
        }

        return mb_strtolower($clean, 'UTF-8');
    }

    /**
     * Menormalisasi string jenjang pendidikan ke nilai standar Filament:
     * 'SMA/SMK', 'D3', 'D4', 'S1', 'S2', 'S3'.
     */
    public static function normalizeDegree(?string $degree): string
    {
        if ($degree === null || trim($degree) === '') {
            return 'S1';
        }

        $trimmed = trim($degree);

        // Jika sudah cocok dengan enum standar, langsung kembalikan nilainya
        if (in_array($trimmed, ['SMA/SMK', 'D3', 'D4', 'S1', 'S2', 'S3'], true)) {
            return $trimmed;
        }

        // Jenjang S3 (Doktoral / Ph.D)
        if (preg_match('/\b(S-?3|Doktoral|Doktor|Doctorate|Doctor|Ph\.?D)\b/i', $trimmed)) {
            return 'S3';
        }

        // Jenjang S2 (Magister / Master)
        if (preg_match('/\b(S-?2|Magister|Master(?:\s+of\b|\'s)?|MBA|M\.Sc|M\.Kom|M\.T|M\.H|M\.Ag|M\.Pd|M\.Si|M\.Eng|M\.Hum|Postgraduate)\b/i', $trimmed)) {
            return 'S2';
        }

        // Jenjang D4 (Diploma 4 / Sarjana Terapan)
        if (preg_match('/\b(D-?4|DIV|D-IV|Diploma\s*4|Sarjana\s+Terapan|S\.Tr)\b/i', $trimmed)) {
            return 'D4';
        }

        // Jenjang S1 (Sarjana / Bachelor)
        if (preg_match('/\b(S-?1|Sarjana|Bachelor(?:\s+of\b|\'s)?|Undergraduate|B\.Sc|B\.Eng|B\.A|B\.Com|B\.Bus|S\.Kom|S\.T(?!\w)|S\.E(?!\w)|S\.Si|S\.Pd|S\.H(?!\w)|S\.Sos|S\.Psi|S\.Farm|S\.Gz|S\.IP|S\.Mn|S\.Hum|S\.Ked)\b/i', $trimmed)) {
            return 'S1';
        }

        // Jenjang SMA/SMK (Sekolah Menengah Atas / Kejuruan / Aliyah)
        if (preg_match('/\b(SMA|SMK|SMU|SLTA|Aliyah|High\s*School|Senior\s+High|Secondary\s+School|Sekolah\s+Menengah(?:\s+Atas|\s+Kejuruan)?)\b/i', $trimmed)) {
            return 'SMA/SMK';
        }

        // Jenjang D3 (Diploma 1, 2, 3 / Associate)
        if (preg_match('/\b(D-?[123]|D[I]{1,3}|Diploma(?:\s*[123])?|Associate(?:\s+Degree)?|Ahli\s*Madya|A\.Md)\b/i', $trimmed)) {
            return 'D3';
        }

        return 'S1';
    }

    /**
     * Mengekstrak riwayat pendidikan dari teks CV.
     * Membatasi pencarian pada bagian PENDIDIKAN jika terdeteksi, untuk meminimalkan kesalahan deteksi.
     *
     * @return array<int, array{degree: string, major: ?string, institution: string}>
     */
    public function parseEducations(string $text): array
    {
        $educations = [];

        $degreeMap = [
            'S3' => '/\b(S3|Doktoral|Doktor|Ph\.?D|Doctor)\b/i',
            'S2' => '/\b(S2|Magister|Master(?:\s+of\b|\'s)?|M\.Sc|M\.Kom|MBA|M\.H|M\.Ag|M\.Pd|M\.Si|M\.Eng|M\.T|M\.Hum)\b/i',
            'S1' => '/\b(S1|Sarjana|Bachelor|Bachelor(?:\s+of\b|\'s)?|S\.Kom|S\.T(?!\w)|S\.E(?!\w)|S\.Si|S\.Pd|S\.H(?!\w)|S\.Sos|S\.Psi|S\.Farm|S\.Gz|S\.IP|S\.Mn|S\.Hum|S\.Ked|B\.Sc|B\.Eng|B\.A|B\.Com)\b/i',
            'D4' => '/\b(D4|Diploma\s*4|DIV|D-?IV)\b/i',
            'D3' => '/\b(D3|Diploma\s*3|DIII|D-?III|Ahli\s*Madya|A\.Md)\b/i',
            'D2' => '/\b(D2|Diploma\s*2|DII|D-?II)\b/i',
            'D1' => '/\b(D1|Diploma\s*1|DI(?!\w)|D-?I)\b/i',
            'SMA/SMK' => '/\b(SMA|SMU|SMK|SLTA|Aliyah|High\s*School|Sekolah\s*Menengah\s*Atas|Sekolah\s*Menengah\s*Kejuruan)\b/i',
        ];

        $majorPattern = '/(?:Jurusan|Program\s*Studi|Prodi|Fakultas|Major|Dept\.?|Department)[:\s]+([A-Za-z][A-Za-z\s]{1,50})'
            .'|(?:English\s+Literature|Sastra\s+Inggris|Teknik\s+Informatika|Teknik\s+Komputer|Teknik\s+Elektro|Teknik\s+Industri|Teknik\s+Sipil|Teknik\s+Mesin'
            .'|Sistem\s+Informasi|Ilmu\s+Komputer|Rekayasa\s+Perangkat\s+Lunak'
            .'|Manajemen\s+Informatika|Manajemen\s+Bisnis|Manajemen\s+Keuangan|Manajemen\s+SDM|Manajemen\s+Pemasaran'
            .'|Ilmu\s+Komunikasi|Ilmu\s+Keperawatan|Ilmu\s+Hukum'
            .'|Desain\s+Komunikasi\s+Visual|Desain\s+Grafis|Desain\s+Produk'
            .'|Hubungan\s+Internasional|Perencanaan\s+Wilayah'
            .'|Computer\s+Science|Information\s+Systems|Software\s+Engineering|Information\s+Technology'
            .'|Business\s+Administration|Data\s+Science|Artificial\s+Intelligence'
            .'|Akuntansi|Psikologi|Kedokteran|Farmasi|Gizi|Agribisnis|Agroteknologi|Kehutanan'
            .'|Arsitektur|Matematika|Fisika|Biologi|Kimia|Manajemen\b|Hukum\b)'
            .'|(?:Bachelor\s+of\s+([A-Za-z\s]{2,40}))'
            .'/iu';

        $institutionPrefixPattern = '(?:Universitas(?:\s+Islam\s+Negeri)?|Institut|Politeknik|Sekolah\s+Tinggi|STMIK|STIE|STIA|STT\b|STKIP|STIMIK|Akademi|University\b|College\b|SMA\b|SMK\b|SMU\b|Sekolah\s+Menengah(?:\s+Atas|\s+Kejuruan)?|Madrasah\s+Aliyah\b)';
        $institutionAbbrevPattern = '(?:UGM|UI(?=\b)|ITB|ITS|IPB|UNPAD|UNDIP|UNAIR|UNS\b|UB\b|UPI|UNY|UNJ|UNSRI|UNHAS|UNEJ|UNLAM|UNRAM|UNTAD|USU\b|UNAND|UNIKA|BINUS|UBAYA|UAJY|UMY|UNISBA|UNMER|UNIKAL|UNDANA|UHAMKA|UAI|UIN|IAIN|STAIN|SMAN|SMKN|SMA|SMK)';
        $institutionSuffixPattern = '(?<![Pp][Tt]\.\s)(?<![Pp][Tt]\s)(?<![Cc][Vv]\.\s)(?<![Cc][Vv]\s)(?<!\bat\s)(?<!\bdi\s)[A-Z][a-zA-Z\s\.]{2,40}\s+(?:University|Institute|College)\b';

        $institutionFullPattern = '/(?:'
            .$institutionPrefixPattern.'\s+[A-Za-z][A-Za-z0-9\s\.\-]{1,50}'
            .'|'.$institutionAbbrevPattern
            .'|'.$institutionSuffixPattern
            .')/u';

        // Cegah pencocokan baris yang merupakan bagian pengalaman kerja
        // Catatan: Rentang tahun seperti (2018 - 2023) lazim ditemukan pada riwayat pendidikan dan tidak boleh diabaikan
        $experienceLinePattern = '/(?:PT\.?\s|CV\.?\s|Tbk\b|Ltd\b|Corp\b|Inc\b)/i';

        $educationText = $this->extractSection($text, [
            'PENDIDIKAN',
            'RIWAYAT PENDIDIKAN',
            'LATAR BELAKANG PENDIDIKAN',
            'EDUCATION',
            'EDUCATIONAL BACKGROUND',
            'ACADEMIC BACKGROUND',
        ]);

        $parseSource = ! empty(trim($educationText)) ? $educationText : $text;
        $lines = explode("\n", $parseSource);
        $totalLines = count($lines);

        for ($i = 0; $i < $totalLines; $i++) {
            $line = trim($lines[$i]);

            if (empty($line) || preg_match($experienceLinePattern, $line) || ! preg_match($institutionFullPattern, $line, $instMatch)) {
                continue;
            }

            $institution = trim(preg_split('/[,|\-–—(]/u', $instMatch[0])[0]);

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
                $isHigherEdu = preg_match('/^(?:Universitas|Institut|Politeknik|Sekolah\s+Tinggi|STMIK|STIE|STIA|STT|University|College)\b/i', $institution);
                if ($hasEduSignal || $isHigherEdu) {
                    $detectedDegree = 'S1';
                }
            }

            if ($detectedDegree === null) {
                continue;
            }

            $detectedMajor = null;

            // Prioritaskan jurusan bidang studi spesifik jika secara eksplisit ditemukan dalam blok konteks
            $specificMajorPattern = '/\b(English\s+Literature|Sastra\s+Inggris|Teknik\s+Informatika|Teknik\s+Komputer|Teknik\s+Elektro|Teknik\s+Industri|Teknik\s+Sipil|Teknik\s+Mesin|Sistem\s+Informasi|Ilmu\s+Komputer|Rekayasa\s+Perangkat\s+Lunak|Manajemen\s+Informatika|Manajemen\s+Bisnis|Manajemen\s+Keuangan|Manajemen\s+SDM|Manajemen\s+Pemasaran|Ilmu\s+Komunikasi|Ilmu\s+Keperawatan|Ilmu\s+Hukum|Desain\s+Komunikasi\s+Visual|Desain\s+Grafis|Computer\s+Science|Information\s+Systems|Software\s+Engineering|Information\s+Technology|Business\s+Administration|Data\s+Science|Akuntansi|Psikologi|Kedokteran|Farmasi|Gizi|Arsitektur|Matematika|Fisika|Biologi|Kimia)\b/i';

            if (preg_match($specificMajorPattern, $contextBlock, $specMatch)) {
                $detectedMajor = ucwords(strtolower(trim($specMatch[1])));
            } elseif (preg_match($majorPattern, $contextBlock, $majorMatch)) {
                $raw = trim(! empty($majorMatch[1]) ? $majorMatch[1] : (! empty($majorMatch[2]) ? $majorMatch[2] : $majorMatch[0]));
                $raw = preg_replace('/\s+\d[\d\s]*$/', '', $raw);
                $detectedMajor = trim(rtrim($raw, ' ,;:|-–/'));

                if (strlen($detectedMajor) >= 2) {
                    $detectedMajor = ucwords(strtolower($detectedMajor));
                } else {
                    $detectedMajor = null;
                }
            }

            $detectedDegree = self::normalizeDegree($detectedDegree);
            $detectedDegree = self::normalizeDegree($detectedDegree);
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
     * Mengekstrak teks pada bagian tertentu dari CV (misal: PENDIDIKAN, KEAHLIAN).
     * Mengembalikan konten teks di antara judul bagian yang cocok dan judul bagian berikutnya.
     *
     * @param  array<int, string>  $headerKeywords
     */
    protected function extractSection(string $text, array $headerKeywords): string
    {
        // Bangun pola regex yang mencocokkan kata kunci header pada baris mandiri
        $keywordsPattern = implode('|', array_map('preg_quote', $headerKeywords));
        $sectionHeaderPattern = '/^[ \t]*(?:'.$keywordsPattern.')\b[ \t:]*(?:[-–—\d\s\/\(\)]+)?$/im';

        if (! preg_match($sectionHeaderPattern, $text, $headerMatch, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $headerEnd = $headerMatch[0][1] + strlen($headerMatch[0][0]);

        // Daftar judul bagian CV yang menandai batas akhir suatu bagian
        $allHeaders = [
            'PENDIDIKAN FORMAL',
            'PENDIDIKAN',
            'RIWAYAT PENDIDIKAN',
            'LATAR BELAKANG PENDIDIKAN',
            'EDUCATION',
            'EDUCATIONAL BACKGROUND',
            'ACADEMIC BACKGROUND',
            'FORMAL EDUCATION',
            'STUDI',
            'PENGALAMAN KERJA',
            'PENGALAMAN PROFESIONAL',
            'RIWAYAT PEKERJAAN',
            'PENGALAMAN',
            'CAREER HISTORY',
            'WORK EXPERIENCES',
            'WORK EXPERIENCE',
            'PROFESSIONAL EXPERIENCE',
            'EMPLOYMENT HISTORY',
            'KEAHLIAN & KEMAMPUAN',
            'KEAHLIAN TEKNIS',
            'KEAHLIAN',
            'KETERAMPILAN',
            'KEMAMPUAN',
            'KOMPETENSI',
            'SKILLS & EXPERTISE',
            'TECHNICAL SKILLS',
            'HARD SKILLS',
            'SOFT SKILLS',
            'SKILLS',
            'SKILL',
            'TOOLS',
            'SERTIFIKASI & PELATIHAN',
            'SERTIFIKASI',
            'SERTIFIKAT',
            'CERTIFICATION',
            'CERTIFICATIONS',
            'PELATIHAN',
            'TRAINING',
            'PENGALAMAN ORGANISASI & PANITIA',
            'PENGALAMAN ORGANISASI',
            'ORGANISASI & PANITIA',
            'ORGANISASI',
            'AKTIVITAS',
            'ACTIVITIES',
            'ORGANIZATIONAL EXPERIENCE',
            'PROYEK',
            'PROJECT',
            'PROJECTS',
            'REFERENSI',
            'REFERENCE',
            'PROFIL PROFESIONAL',
            'PROFIL',
            'TENTANG SAYA',
            'RINGKASAN',
            'SUMMARY',
            'OBJECTIVE',
            'PROFILE',
        ];

        $nextHeaderPattern = '/^[ \t]*(?:'.implode('|', array_map('preg_quote', $allHeaders)).')\b[ \t:]*(?:[-–—\d\s\/\(\)]+)?$/im';

        $remaining = substr($text, $headerEnd);

        if (preg_match($nextHeaderPattern, $remaining, $nextMatch, PREG_OFFSET_CAPTURE)) {
            return substr($remaining, 0, $nextMatch[0][1]);
        }

        return $remaining;
    }

    /**
     * Mengekstrak riwayat pengalaman kerja dari teks CV.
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
            .'))/ixu';

        $companyPrefixPattern = '(?:PT\.?\s+|CV\.?\s+|Yayasan\s+|Koperasi\s+|Bank\s+|BUMN\s+|Dinas\s+|Kementerian\s+|Badan\s+|Lembaga\s+)';
        $companyPattern = '/(?:'.$companyPrefixPattern.'[A-Za-z0-9][A-Za-z0-9\s\.\-,&]{1,50}'
            .'|(?:\bat\s|\bdi\s|\bpada\s|\bin\s)([A-Z][A-Za-z0-9\s\.\-&]{2,50}?)\s*(?=\n|,|\||–|-|$)'
            .'|(?:Gojek|Tokopedia|Shopee|Traveloka|Bukalapak|Grab|OVO|Tiket|Blibli|Lazada|Zalora'
            .'|Pertamina|PLN|Telkom|BRI|BNI|Mandiri|BCA|CIMB|Danamon|Astra|Unilever|Indofood'
            .'|Mayora|Kalbe|Kimia\s+Farma|Danpac)(?:\s+[A-Za-z0-9\s]{0,30})?'
            .')/i';

        $positionKeywords = [
            'Backend Developer',
            'Frontend Developer',
            'Fullstack Developer',
            'Full Stack Developer',
            'Software Engineer',
            'Web Developer',
            'Mobile Developer',
            'Android Developer',
            'iOS Developer',
            'DevOps Engineer',
            'Data Analyst',
            'Data Scientist',
            'Data Engineer',
            'Machine Learning Engineer',
            'UI/UX Designer',
            'UI Designer',
            'UX Designer',
            'Product Manager',
            'Project Manager',
            'QA Engineer',
            'Quality Assurance',
            'System Administrator',
            'Network Engineer',
            'Technical Lead',
            'Tech Lead',
            'Engineering Manager',
            'CTO',
            'CEO',
            'COO',
            'CFO',
            'Scrum Master',
            'Business Analyst',
            'Cloud Engineer',
            'Security Engineer',
            'Database Administrator',
            'DBA',
            'IT Support',
            'Help Desk',
            'Analis Data',
            'Pengembang Perangkat Lunak',
            'Pengembang Web',
            'Pengembang Mobile',
            'Manajer Proyek',
            'Manajer Produk',
            'Manajer IT',
            'Kepala Divisi',
            'Kepala Bagian',
            'Staf IT',
            'Staff IT',
            'Staf Teknis',
            'Teknisi',
            'Administrator Sistem',
            'Konsultan IT',
            'Konsultan',
            'Freelance',
            'Magang',
            'Intern',
            'Internship',
            'Supervisor',
            'Koordinator',
            'Asisten Manajer',
            'General Manager',
            'Direktur',
            'E-commerce & Ads Operations',
            'E-commerce Business Owner',
            'E Commerce Operation Officer',
            'Customer Service Marketplace',
            'Admin Marketplace',
            'Customer Service Staff',
            'Customer Service',
            'Admin E-commerce',
            'Ads Support',
            'Admin & Customer Service',
            'Operations Staff',
            'Claim Analyst',
            'Sales Administration',
            'Commercial Support',
            'HR Generalist',
            'Purchasing Staff',
            'Personal Assistant',
            'Compensation & Benefit',
            'Developer',
            'Engineer',
            'Programmer',
            'Designer',
            'Manager',
            'Specialist',
            'Staff',
            'Officer',
            'Analyst',
            'Consultant',
            'Coordinator',
            'Supervisor',
            'Owner',
            'Admin',
        ];

        $noiseWords = '/^(?:contract|fulltime|full-time|part-time|internship|magang|freelance|remote|hybrid|onsite)$/i';

        // Batasi pencarian pada bagian pengalaman jika terdeteksi
        $expSectionText = $this->extractSection($text, [
            'PENGALAMAN KERJA',
            'PENGALAMAN PROFESIONAL',
            'RIWAYAT PEKERJAAN',
            'PENGALAMAN',
            'CAREER HISTORY',
            'WORK EXPERIENCES',
            'WORK EXPERIENCE',
            'PROFESSIONAL EXPERIENCE',
            'EMPLOYMENT HISTORY',
            'EXPERIENCES',
            'EXPERIENCE',
        ]);
        $parseSource = ! empty(trim($expSectionText)) ? $expSectionText : $text;

        $lines = explode("\n", $parseSource);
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

                $lineWithoutDate = preg_replace($dateRegex, '', $line);
                $lineWithoutDate = trim(preg_replace('/[()\[\]\t]/u', ' ', $lineWithoutDate));
                $lineWithoutDate = trim(preg_replace('/(?<!\w)[-–—]+|[-–—]+(?!\w)/u', ' ', $lineWithoutDate));
                $lineWithoutDate = preg_replace('/\s+/', ' ', $lineWithoutDate);

                // Jika baris tanpa tanggal mengandung institusi pendidikan, lewati (termasuk riwayat pendidikan)
                if (preg_match('/\b(Universitas|Institut|Politeknik|Sekolah\s+Tinggi|SMA|SMK|University|College)\b/i', $lineWithoutDate)) {
                    continue;
                }

                $contextParts = [];
                for ($j = max(0, $i - 2); $j <= min($totalLines - 1, $i + 2); $j++) {
                    $contextParts[] = $lines[$j];
                }
                $contextBlock = implode(' ', $contextParts);

                $position = null;
                $company = null;

                // Periksa apakah baris memiliki format "Posisi at/di/pada/in Perusahaan"
                if (preg_match('/^(.*?)\s+(?:at|di|pada|in)\s+(.*?)$/i', $lineWithoutDate, $atMatch)) {
                    $candidatePos = trim($atMatch[1]);
                    $candidateComp = trim($atMatch[2]);
                    if (strlen($candidatePos) >= 3 && strlen($candidateComp) >= 2) {
                        $position = ucwords(strtolower($candidatePos));
                        $company = ucwords(strtolower($candidateComp));
                    }
                }

                // Periksa baris berikutnya ($i + 1) untuk mendeteksi posisi pekerjaan
                $nextLine = ($i + 1 < $totalLines) ? trim($lines[$i + 1]) : '';
                if (preg_match($noiseWords, $nextLine)) {
                    $nextLine = ($i + 2 < $totalLines) ? trim($lines[$i + 2]) : '';
                }

                $nextLineIsPosition = false;
                if (! empty($nextLine) && ! preg_match('/^[•\-\*]/', $nextLine) && strlen($nextLine) <= 60 && ! preg_match($dateRegex, $nextLine)) {
                    foreach ($positionKeywords as $role) {
                        if (stripos($nextLine, $role) !== false) {
                            $nextLineIsPosition = true;
                            if (! $position) {
                                $position = ucwords(strtolower($nextLine));
                            }
                            break;
                        }
                    }
                }

                // Jika lineWithoutDate memiliki konten:
                if (! empty($lineWithoutDate) && strlen($lineWithoutDate) >= 2) {
                    if ($nextLineIsPosition && ! $company) {
                        // Bersihkan suffix lokasi seperti "- Cilandak, South Jakarta"
                        $cleanComp = preg_replace('/\s*[-–—|]\s*(?:Jakarta|Bekasi|Depok|Bandung|Tangerang|Bogor|Surabaya|Semarang|Medan|Padang|[A-Z][a-z]+).*$/i', '', $lineWithoutDate);
                        $cleanComp = preg_replace('/\s*\(.*?\)/', '', $cleanComp);
                        $company = ucwords(strtolower(trim($cleanComp)));
                    } else {
                        // Periksa apakah lineWithoutDate merupakan posisi kerja yang dikenali
                        $matchedPos = null;
                        $matchedPosLen = 0;
                        foreach ($positionKeywords as $role) {
                            if (stripos($lineWithoutDate, $role) !== false && strlen($role) > $matchedPosLen) {
                                $matchedPos = ucwords(strtolower($role));
                                $matchedPosLen = strlen($role);
                            }
                        }
                        if ($matchedPos) {
                            $position = $matchedPos;
                        } elseif (! $company && strlen($lineWithoutDate) <= 50) {
                            $company = ucwords(strtolower($lineWithoutDate));
                        }
                    }
                }

                // Jika perusahaan masih kosong, periksa baris-baris sebelum tanggal ($i - 1 hingga $i - 3)
                if (! $company) {
                    for ($prev = $i - 1; $prev >= max(0, $i - 3); $prev--) {
                        $prevLine = trim($lines[$prev]);
                        if (empty($prevLine) || preg_match('/^[•\-\*]/', $prevLine)) {
                            continue;
                        }
                        if (preg_match('/^(?:experience|pengalaman|riwayat|work|employment|keahlian|skills?|pendidikan|education|profil|profile|summary|ringkasan|tentang\s+saya|about\s+me|kontak|contact|sertifikasi|certifications?|hobi|hobbies|referensi|references)\b/i', $prevLine)) {
                            continue;
                        }
                        if (str_contains($prevLine, ')') && ! str_contains($prevLine, '(') && $prev > 0) {
                            $prevLine = trim($lines[$prev - 1]).' '.$prevLine;
                            $prev--;
                        }
                        $cleanLine = preg_replace('/\s*\(.*?\)/', '', $prevLine);
                        $cleanLine = preg_replace('/^(?:\bat\b|\bdi\b|\bpada\b|\bin\b)\s+/i', '', trim($cleanLine));
                        if (strlen($cleanLine) >= 2 && strlen($cleanLine) <= 60 && ! preg_match($dateRegex, $cleanLine)) {
                            $company = ucwords(strtolower($cleanLine));
                            break;
                        }
                    }
                }

                // Fallback pencarian perusahaan menggunakan regex pattern pada contextBlock
                if (! $company && preg_match($companyPattern, $contextBlock, $compMatch)) {
                    $rawCompany = trim($compMatch[0]);
                    $rawCompany = preg_replace('/^(?:\bat\b|\bdi\b|\bpada\b|\bin\b)\s+/i', '', $rawCompany);
                    $company = ucwords(strtolower($rawCompany));
                }

                // Jika posisi masih belum ditemukan, cari dari contextBlock
                if (! $position) {
                    $posMatchLen = 0;
                    foreach ($positionKeywords as $role) {
                        if (stripos($contextBlock, $role) !== false && strlen($role) > $posMatchLen) {
                            $position = ucwords(strtolower($role));
                            $posMatchLen = strlen($role);
                        }
                    }
                }

                // Bersihkan tanda baca dan suffix lokasi pada nama perusahaan
                if ($company) {
                    $company = preg_replace('/\s*[-–—|,]\s*(?:Jakarta|Bekasi|Depok|Bandung|Tangerang|Bogor|Surabaya|Semarang|Medan|Padang|Cilandak|Sawahlunto|[A-Z][a-z]+).*$/i', '', $company);
                    $company = preg_replace('/\s+(?:Central|South|North|East|West)\s+(?:Jakarta|Java|Sumatera|Tangerang|Bogor)\b/i', '', $company);
                    $company = trim(rtrim($company, ' .-,;:'));
                    $company = preg_replace('/\bPt\b\.?/i', 'PT', $company);
                    $company = preg_replace('/\bCv\b\.?/i', 'CV', $company);

                    if (strlen($company) < 3 || preg_match('/^(?:Sumatera|Jakarta|Java|Indonesia|Kota|Kabupaten)$/i', $company)) {
                        $company = null;
                    }
                }

                // Validasi pengaman: abaikan jika perusahaan adalah institusi pendidikan, organisasi mahasiswa, header bagian CV, atau murni nama jabatan
                if ($company && (
                    preg_match('/\b(Universitas|Institut|Politeknik|Sekolah\s+Tinggi|SMA|SMK|Mahasiswa|Himpunan|BEM|DPM|Osis|Ikatan\s+Mahasiswa)\b/i', $company)
                    || preg_match('/^(?:Keahlian|Skills?|Pendidikan|Education|Profil|Profile|Summary|Ringkasan|Tentang\s+Saya|About\s+Me|Data\s+Pribadi|Kontak|Contact|Sertifikasi|Certifications?|Hobi|Hobbies|Referensi|References)$/i', $company)
                    || preg_match('/^(?:HR\s+Generalist|Human\s+Resources|Purchasing\s+Staff|Personal\s+Assistant|Marketing\s+Staff|Sales\s+Staff|Accounting\s+Staff|Finance\s+Staff|Admin\s+Staff|Operations?\s+Staff|General\s+Affairs|Customer\s+Service|Social\s+Media\s+Specialist|Content\s+Creator|Digital\s+Marketing)$/i', $company)
                )) {
                    $company = null;
                }
                if ($position && preg_match('/\b(Universitas|Institut|Politeknik|Sekolah\s+Tinggi|SMA|SMK|Mahasiswa)\b/i', $position)) {
                    $position = null;
                }

                if (! $company && ! $position) {
                    continue;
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
                    $cleanComp = preg_replace('/\bPt\b\.?/i', 'PT', $cleanComp);
                    $cleanComp = preg_replace('/\bCv\b\.?/i', 'CV', $cleanComp);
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
     * Mengekstrak daftar keahlian beserta estimasi tahun pengalaman dari teks.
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
            'KEAHLIAN',
            'KETERAMPILAN',
            'KEMAMPUAN',
            'KOMPETENSI',
            'SKILLS',
            'SKILL',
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
     * Memeriksa apakah parser AI sebaiknya digunakan (apakah API key Gemini atau OpenAI sudah dikonfigurasi).
     */
    public function shouldUseAi(): bool
    {
        return ! empty(config('services.gemini.api_key')) || ! empty(config('services.openai.api_key'));
    }

    /**
     * Memproses dokumen secara langsung menggunakan Gemini Multimodal Vision API (misal: untuk CV format gambar atau Canva/flattened PDF).
     *
     * @return array{
     *     personal_info: array{name: ?string, email: ?string, phone: ?string, age: ?int, location: ?string},
     *     educations: array<int, array{degree: string, major: ?string, institution: string}>,
     *     experiences: array<int, array{company: ?string, position: ?string, start_date: ?string, end_date: ?string}>,
     *     skills: array<int, array{name: string, year_experience: int}>
     * }|null
     */
    public function parseDocumentMultimodal(CandidateDocuments $document): ?array
    {
        $geminiKey = config('services.gemini.api_key');
        if (empty($geminiKey)) {
            return null;
        }

        $disk = Storage::disk('local')->exists($document->file_path) ? 'local' : (Storage::disk('public')->exists($document->file_path) ? 'public' : null);
        if (! $disk) {
            return null;
        }

        $absolutePath = Storage::disk($disk)->path($document->file_path);
        if (! file_exists($absolutePath) || filesize($absolutePath) === 0) {
            return null;
        }

        $extension = strtolower(pathinfo($document->filename ?? $document->file_path, PATHINFO_EXTENSION));
        $mimeMap = [
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
        ];

        $mimeType = $mimeMap[$extension] ?? null;
        if (! $mimeType) {
            return null;
        }

        $prompt = <<<'PROMPT'
You are an expert HR recruiter CV parser. Extract all candidate details from this CV document into strict JSON only without markdown formatting.

Format schema:
{
  "personal_info": {
    "name": "Candidate Full Name (extract actual person's name, NEVER a job title like 'Fullstack Developer')",
    "email": "candidate@email.com",
    "phone": "081234567890",
    "age": 25,
    "location": "Jakarta Selatan"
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

RULES FOR DEGREE:
- "degree" in each education item MUST be strictly one of these exact values: "SMA/SMK", "D3", "D4", "S1", "S2", "S3".
- Map Bachelor / Sarjana / Undergraduate / B.Sc / B.A / S.Kom to "S1".
- Map SMA / SMK / SMU / High School / Secondary School to "SMA/SMK".
- Map Diploma 3 / D3 / Associate Degree to "D3".
- Map Diploma 4 / D4 / Sarjana Terapan to "D4".
- Map Master / Magister / S2 / Postgraduate to "S2".
- Map Doctor / Doctorate / Ph.D / Doktor / S3 to "S3".
- Never output raw values like "Bachelor", "Associate", "SMA", "SMK", or "High School" directly.
PROMPT;

        try {
            $base64Data = base64_encode(file_get_contents($absolutePath));
            $configuredModel = config('services.gemini.model', 'gemini-3.1-flash-lite');
            $geminiModels = array_values(array_unique(array_filter([
                $configuredModel,
                'gemini-3.1-flash-lite',
                'gemini-3.7-flash',
                'gemini-3.6-flash',
            ])));

            foreach ($geminiModels as $geminiModel) {
                $attempt = 0;
                $maxAttempts = 3;

                while ($attempt < $maxAttempts) {
                    $attempt++;
                    $response = Http::timeout(90)
                        ->post("https://generativelanguage.googleapis.com/v1beta/models/{$geminiModel}:generateContent?key={$geminiKey}", [
                            'contents' => [
                                [
                                    'parts' => [
                                        ['text' => $prompt],
                                        [
                                            'inlineData' => [
                                                'mimeType' => $mimeType,
                                                'data' => $base64Data,
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'generationConfig' => [
                                'responseMimeType' => 'application/json',
                            ],
                        ]);

                    if ($response->successful()) {
                        $jsonText = $response->json('candidates.0.content.parts.0.text');
                        if (! empty($jsonText)) {
                            $decoded = $this->decodeAiJson($jsonText);
                            if ($decoded !== null) {
                                return $decoded;
                            }
                        }
                        break;
                    }

                    if (in_array($response->status(), [429, 503]) && $attempt < $maxAttempts) {
                        sleep(2);

                        continue;
                    }

                    Log::warning('CvParserService: Multimodal Gemini call failed.', [
                        'status' => $response->status(),
                        'model' => $geminiModel,
                        'body' => substr($response->body(), 0, 200),
                    ]);
                    break;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('CvParserService: Multimodal parsing exception.', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Memproses teks mentah CV menggunakan AI (Gemini atau OpenAI API) ke dalam skema JSON terstruktur.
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
        // Batasi panjang teks maksimal ~8.000 karakter untuk mencegah prompt berukuran terlalu besar (mencakup 2-3 halaman CV)
        if (strlen($rawText) > 8000) {
            $rawText = substr($rawText, 0, 8000);
        }

        $prompt = <<<PROMPT
You are an expert HR recruiter CV parser. Extract all relevant details from the candidate CV text below and output strict JSON only without markdown formatting.

Format schema:
{
  "personal_info": {
    "name": "Candidate Full Name (extract actual person's name, NEVER a job title like 'Fullstack Developer')",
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

RULES FOR DEGREE:
- "degree" in each education item MUST be strictly one of these exact values: "SMA/SMK", "D3", "D4", "S1", "S2", "S3".
- Map Bachelor / Sarjana / Undergraduate / B.Sc / B.A / S.Kom to "S1".
- Map SMA / SMK / SMU / High School / Secondary School to "SMA/SMK".
- Map Diploma 3 / D3 / Associate Degree to "D3".
- Map Diploma 4 / D4 / Sarjana Terapan to "D4".
- Map Master / Magister / S2 / Postgraduate to "S2".
- Map Doctor / Doctorate / Ph.D / Doktor / S3 to "S3".
- Never output raw values like "Bachelor", "Associate", "SMA", "SMK", or "High School" directly.

CV Text:
{$rawText}
PROMPT;

        try {
            // Coba API Gemini terlebih dahulu
            $geminiKey = config('services.gemini.api_key');
            if (! empty($geminiKey)) {
                $configuredModel = config('services.gemini.model', 'gemini-3.1-flash-lite');
                $geminiModels = array_values(array_unique(array_filter([
                    $configuredModel,
                    'gemini-3.1-flash-lite',
                    'gemini-3.7-flash',
                    'gemini-3.6-flash',
                ])));

                foreach ($geminiModels as $geminiModel) {
                    $attempt = 0;
                    $maxAttempts = 2;

                    while ($attempt < $maxAttempts) {
                        $attempt++;
                        $response = Http::timeout(30)
                            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$geminiModel}:generateContent?key={$geminiKey}", [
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
                                    'model' => $geminiModel,
                                    'finish_reason' => $response->json('candidates.0.finishReason'),
                                ]);
                            } else {
                                $decoded = $this->decodeAiJson($jsonText);
                                if ($decoded !== null) {
                                    return $decoded;
                                }
                            }
                            break;
                        }

                        if (in_array($response->status(), [429, 503]) && $attempt < $maxAttempts) {
                            sleep(1);

                            continue;
                        }

                        Log::warning("CvParserService: Gemini API with model {$geminiModel} failed", [
                            'status' => $response->status(),
                            'body' => substr($response->body(), 0, 200),
                        ]);
                        break;
                    }
                }
            }

            // Coba API OpenAI sebagai alternatif
            $openaiKey = config('services.openai.api_key');
            if (! empty($openaiKey)) {
                $response = Http::timeout(30)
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
     * Mendekode respons JSON dari AI, membersihkan format blok markdown jika ada, dan memvalidasi skema data.
     *
     * @return array<string, mixed>|null
     */
    protected function decodeAiJson(string $jsonText): ?array
    {
        // Bersihkan pembungkus format markdown (```json ... ``` atau ``` ... ```)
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

        // Pastikan kunci array yang diperlukan selalu bertipe array
        $decoded['educations'] = is_array($decoded['educations'] ?? null) ? $decoded['educations'] : [];
        $decoded['experiences'] = is_array($decoded['experiences'] ?? null) ? $decoded['experiences'] : [];
        $decoded['skills'] = is_array($decoded['skills'] ?? null) ? $decoded['skills'] : [];

        // Normalisasi format email menjadi huruf kecil semua
        if (is_array($decoded['personal_info']) && ! empty($decoded['personal_info']['email'])) {
            $cleanEmail = self::sanitizeCandidateEmail((string) $decoded['personal_info']['email']);
            $decoded['personal_info']['email'] = $cleanEmail !== '' ? $cleanEmail : null;
        }

        // Normalisasi jenjang pendidikan ke nilai standar Filament
        foreach ($decoded['educations'] as &$edu) {
            if (is_array($edu)) {
                $edu['degree'] = self::normalizeDegree($edu['degree'] ?? null);
            }
        }
        unset($edu);

        return $decoded;
    }

    /**
     * Mengekstrak teks polos dari rekaman CandidateDocuments.
     * Mendukung format PDF, DOCX, DOC, dan TXT berdasarkan ekstensi berkas.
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
     * Mengekstrak teks dari berkas PDF menggunakan library smalot/pdfparser.
     */
    public function extractFromPdf(string $absolutePath): string
    {
        $currentMemory = ini_get('memory_limit');
        if ((int) $currentMemory < 1024 && ! str_contains($currentMemory, '-1')) {
            @ini_set('memory_limit', '1024M');
        }

        try {
            $config = new Config;
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(50 * 1024 * 1024);
            $parser = new PdfParser([], $config);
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
     * Mengekstrak teks dari berkas DOC/DOCX menggunakan library phpoffice/phpword.
     * Menelusuri seluruh bagian, tabel, header, dan footer untuk mengumpulkan teks dengan jeda baris yang rapi.
     */
    public function extractFromWord(string $absolutePath): string
    {
        try {
            $phpWord = WordIOFactory::load($absolutePath);
            $lines = [];

            foreach ($phpWord->getSections() as $section) {
                // Ekstraksi teks pada bagian header
                foreach ($section->getHeaders() as $header) {
                    $this->collectTextFromContainer($header, $lines);
                }

                // Ekstraksi teks pada bagian isi dokumen
                $this->collectTextFromContainer($section, $lines);

                // Ekstraksi teks pada bagian footer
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
     * Mengumpulkan teks secara rekursif dari kontainer PhpWord (section, table row, cell, text run).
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
                // Telusuri struktur tabel: baris -> sel -> elemen teks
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
                // Telusuri kontainer anak (TextRun atau kontainer lainnya) secara rekursif
                $this->collectTextFromContainer($element, $lines);
            }
        }
    }
}
