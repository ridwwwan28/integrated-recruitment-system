<?php

namespace App\Services;

use ZipArchive;

class CvAttachmentSelectionService
{
    /**
     * Memilih satu berkas CV terbaik dari daftar kandidat lampiran dokumen (PDF, DOCX, DOC).
     *
     * @param  array<int, array{content: string, extension: string, original_name: ?string}>  $candidates
     * @return array{content: string, extension: string, original_name: ?string}|null
     */
    public function selectBestCvAttachment(array $candidates): ?array
    {
        if (empty($candidates)) {
            return null;
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $best = null;
        $bestScore = PHP_INT_MIN;
        $bestExtBonus = -1;

        foreach ($candidates as $candidate) {
            $content = (string) ($candidate['content'] ?? '');
            $extension = strtolower((string) ($candidate['extension'] ?? ''));
            $filename = (string) ($candidate['original_name'] ?? '');

            $totalScore = $this->scoreFilename($filename) + $this->scoreContent($content, $extension);
            $extBonus = $extension === 'pdf' ? 1 : 0;

            if ($best === null || $totalScore > $bestScore || ($totalScore === $bestScore && $extBonus > $bestExtBonus)) {
                $bestScore = $totalScore;
                $bestExtBonus = $extBonus;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Membongkar arsip ZIP dan mengembalikan seluruh dokumen valid (PDF, DOCX, DOC) di dalamnya.
     *
     * @return array<int, array{content: string, extension: string, original_name: string}>
     */
    public function extractDocumentsFromZip(string $rawZipContent): array
    {
        if ($rawZipContent === '' || ! class_exists(ZipArchive::class)) {
            return [];
        }

        $tempZipPath = tempnam(sys_get_temp_dir(), 'cv_zip_');
        if ($tempZipPath === false) {
            return [];
        }

        file_put_contents($tempZipPath, $rawZipContent);

        $documents = [];
        $zip = new ZipArchive;

        try {
            if ($zip->open($tempZipPath) === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    $entryName = $stat['name'] ?? '';

                    // Abaikan direktori, metadata macOS (__MACOSX), dan berkas tersembunyi
                    if ($entryName === '' || str_ends_with($entryName, '/') || str_contains($entryName, '__MACOSX') || str_starts_with(basename($entryName), '.')) {
                        continue;
                    }

                    $baseName = basename($entryName);
                    $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));

                    if (! in_array($ext, ['pdf', 'docx', 'doc'], true)) {
                        continue;
                    }

                    $extractedContent = $zip->getFromIndex($i);
                    if ($extractedContent !== false && $extractedContent !== '') {
                        $documents[] = [
                            'content' => $extractedContent,
                            'extension' => $ext,
                            'original_name' => $baseName,
                        ];
                    }
                }

                $zip->close();
            }
        } finally {
            @unlink($tempZipPath);
        }

        return $documents;
    }

    /**
     * Menilai kesesuaian nama berkas terhadap indikasi CV atau dokumen non-CV (surat lamaran, ijazah, portofolio).
     */
    public function scoreFilename(string $filename): int
    {
        if (trim($filename) === '') {
            return 0;
        }

        $nameWithoutExt = pathinfo($filename, PATHINFO_FILENAME);
        // Normalisasi pemisah (_ - .) dan CamelCase agar batas kata \b akurat mendeteksi token seperti CV_Budi atau CoverLetter
        $normalized = (string) preg_replace('/[_\-\.\(\)\[\],]+/', ' ', $nameWithoutExt);
        $normalized = (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $normalized);
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $normalized)), 'UTF-8');

        $score = 0;

        if (preg_match('/\b(?:cv|curriculum\s+vitae|resume|daftar\s+riwayat\s+hidup|riwayat\s+hidup)\b/u', $normalized)) {
            $score += 50;
        } elseif (preg_match('/\b(?:biodata|profil|profile)\b/u', $normalized)) {
            $score += 20;
        }

        if (preg_match('/\b(?:surat\s+lamaran|cover\s+letter|lamaran\s+kerja|application\s+letter|motivation\s+letter)\b/u', $normalized)) {
            $score -= 60;
        }

        if (preg_match('/\b(?:ijazah|transkrip|transcript|sertifikat|certificate|ktp|sim|npwp|kk|kartu\s+keluarga|skck|paklaring|referensi|rekomendasi|slip\s+gaji|pas\s+foto|foto|portofolio|portfolio)\b/u', $normalized)) {
            $score -= 50;
        }

        return $score;
    }

    /**
     * Menilai isi teks dokumen untuk membedakan CV dari surat lamaran kerja atau dokumen pendukung lain.
     */
    public function scoreContent(string $rawContent, string $extension): int
    {
        if ($rawContent === '' || ! in_array($extension, ['pdf', 'docx', 'doc'], true)) {
            return 0;
        }

        $extractedText = $this->extractPlainTextFromBytes($rawContent, $extension);
        $cleanText = trim(CvParserService::sanitizeUtf8($extractedText));

        // Dokumen gambar/Canva tanpa lapisan teks (< 50 karakter) dibiarkan netral agar tidak kalah dari surat lamaran teks
        if (mb_strlen($cleanText) < 50) {
            return 0;
        }

        $lower = mb_strtolower($cleanText, 'UTF-8');
        $score = 0;

        // Sinyal struktur CV
        if (preg_match('/\b(?:curriculum\s+vitae|daftar\s+riwayat\s+hidup|resume)\b/u', $lower)) {
            $score += 30;
        }
        if (preg_match('/\b(?:pengalaman\s+kerja|riwayat\s+pekerjaan|work\s+experiences?|professional\s+experiences?|employment\s+history)\b/u', $lower)) {
            $score += 25;
        }
        if (preg_match('/\b(?:pendidikan|riwayat\s+pendidikan|education|educational\s+background|academic\s+background)\b/u', $lower)) {
            $score += 20;
        }
        if (preg_match('/\b(?:keahlian|keterampilan|skills?|competencies)\b/u', $lower)) {
            $score += 20;
        }
        if (preg_match('/(?:19|20)\d{2}\s*(?:[-–—\/]|s\/d|sampai|to)\s*(?:(?:19|20)\d{2}|sekarang|present|current|saat\s+ini)/u', $lower)) {
            $score += 15;
        }
        if (preg_match('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $lower) && preg_match('/(?:\+?62|08)\d{7,}/', (string) preg_replace('/[\s\-().]/', '', $lower))) {
            $score += 10;
        }

        // Sinyal kuat surat lamaran kerja / cover letter
        if (preg_match('/\b(?:kepada\s+yth|yang\s+terhormat|dengan\s+hormat|dear\s+(?:hiring|hr|sir|madam|recruiter)|to\s+whom\s+it\s+may\s+concern)\b/u', $lower)) {
            $score -= 25;
        }
        if (preg_match('/\b(?:saya\s+yang\s+bertanda\s+tangan|bermaksud\s+(?:untuk\s+)?melamar|mengajukan\s+lamaran|i\s+am\s+writing\s+to\s+apply|please\s+find\s+(?:attached|enclosed))\b/u', $lower)) {
            $score -= 30;
        }
        if (preg_match('/\b(?:besar\s+harapan\s+saya|atas\s+perhatian\s+bapak\/ibu|demikian\s+surat\s+lamaran|hormat\s+saya|yours\s+(?:sincerely|faithfully))\b/u', $lower)) {
            $score -= 25;
        }

        // Sinyal kuat dokumen pendukung administratif (ijazah, transkrip, KTP, SKCK)
        if (preg_match('/\b(?:ijazah|transkrip\s+nilai|indeks\s+prestasi|kartu\s+tanda\s+penduduk|surat\s+keterangan\s+catatan\s+kepolisian|menyatakan\s+bahwa\s+yang\s+bersangkutan)\b/u', $lower)) {
            $score -= 35;
        }

        if ($score > 0 && mb_strlen($cleanText) >= 300) {
            $score += 5;
        }

        return $score;
    }

    /**
     * Mengekstrak teks polos dari konten biner PDF atau Word melalui berkas sementara.
     */
    protected function extractPlainTextFromBytes(string $rawContent, string $extension): string
    {
        $tempPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cv_sel_'.uniqid('', true).'.'.$extension;
        if (@file_put_contents($tempPath, $rawContent) === false) {
            return '';
        }

        try {
            $parser = app(CvParserService::class);

            return match ($extension) {
                'pdf' => $parser->extractFromPdf($tempPath),
                'docx', 'doc' => $parser->extractFromWord($tempPath),
                default => '',
            };
        } catch (\Throwable) {
            return '';
        } finally {
            @unlink($tempPath);
        }
    }
}
