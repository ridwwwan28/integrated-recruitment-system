<?php

namespace App\Services;

use App\Models\Applications;
use App\Models\CandidateDocuments;
use App\Models\CandidateSkills;
use App\Models\Skills;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use Smalot\PdfParser\Parser as PdfParser;

class CvParserService
{
    /**
     * Parse text/file from application candidate documents and attach matched skills.
     *
     * @return array<int, string> List of matched skill names
     */
    public function parseAndExtractSkills(Applications $application, ?string $rawText = null): array
    {
        $candidate = $application->candidate;

        if (! $candidate) {
            return [];
        }

        // Build text to parse: either provided raw text, candidate_documents CV file contents, or candidate attributes
        $textToParse = $rawText ?? '';

        if (empty($textToParse)) {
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
                $textToParse = $this->extractTextFromDocument($cvDoc);
            }
        }

        // Fallback: concatenate candidate details and location
        if (empty($textToParse)) {
            $textToParse = implode(' ', [
                $candidate->name,
                $candidate->location ?? '',
                $candidate->email ?? '',
            ]);
        }

        $allSkills = Skills::all();
        $matchedSkills = [];

        foreach ($allSkills as $skill) {
            $pattern = '/\b'.preg_quote($skill->name, '/').'\b/i';

            if (preg_match($pattern, $textToParse)) {
                $matchedSkills[] = $skill->name;

                // Create candidate skill if it doesn't already exist
                CandidateSkills::firstOrCreate(
                    [
                        'candidate_id' => $candidate->id,
                        'skill_id' => $skill->id,
                    ],
                    [
                        'year_experience' => 3, // Default estimated experience years
                    ]
                );
            }
        }

        return $matchedSkills;
    }

    /**
     * Extract plain text from a CandidateDocuments record.
     * Supports PDF, DOCX, DOC, and TXT based on file extension.
     */
    private function extractTextFromDocument(CandidateDocuments $document): string
    {
        if (! Storage::disk('local')->exists($document->file_path)) {
            return '';
        }

        $extension = strtolower(pathinfo($document->filename ?? $document->file_path, PATHINFO_EXTENSION));
        $absolutePath = Storage::disk('local')->path($document->file_path);

        return match ($extension) {
            'pdf' => $this->extractFromPdf($absolutePath),
            'docx', 'doc' => $this->extractFromWord($absolutePath),
            default => Storage::disk('local')->get($document->file_path) ?? '',
        };
    }

    /**
     * Extract text from a PDF file using smalot/pdfparser (Pure PHP).
     */
    private function extractFromPdf(string $absolutePath): string
    {
        try {
            $parser = new PdfParser();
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
     */
    private function extractFromWord(string $absolutePath): string
    {
        try {
            $phpWord = WordIOFactory::load($absolutePath);
            $text = '';

            foreach ($phpWord->getSections() as $section) {
                foreach ($section->getElements() as $element) {
                    if (method_exists($element, 'getText')) {
                        $text .= ' '.$element->getText();
                    } elseif (method_exists($element, 'getElements')) {
                        foreach ($element->getElements() as $child) {
                            if (method_exists($child, 'getText')) {
                                $text .= ' '.$child->getText();
                            }
                        }
                    }
                }
            }

            return trim($text);
        } catch (\Throwable $e) {
            Log::warning('CvParserService: DOCX text extraction failed.', [
                'file' => $absolutePath,
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }
}
