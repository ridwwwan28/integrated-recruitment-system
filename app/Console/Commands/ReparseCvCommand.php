<?php

namespace App\Console\Commands;

use App\Models\Candidates;
use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cv:reparse {candidate_id? : ID kandidat yang ingin di-parse ulang} {--all : Parse ulang semua kandidat dengan data tidak lengkap} {--force-heuristic : Paksa penggunaan parser heuristik tanpa AI}')]
#[Description('Parse ulang dokumen CV kandidat dan hitung ulang skor lamaran')]
class ReparseCvCommand extends Command
{
    /**
     * Menjalankan perintah console.
     */
    public function handle(CvParserService $parser, ScoringEngineService $scoring): int
    {
        $candidateId = $this->argument('candidate_id');
        $all = $this->option('all');
        $forceHeuristic = (bool) $this->option('force-heuristic');

        if (! $candidateId && ! $all) {
            $this->error('Harap tentukan candidate_id atau gunakan opsi --all.');

            return self::FAILURE;
        }

        $query = Candidates::with(['documents', 'applications.vacancy']);

        if ($candidateId) {
            $query->where('id', $candidateId);
        } else {
            // Cari kandidat yang memiliki data tidak lengkap
            $query->whereDoesntHave('educations')
                ->orWhereDoesntHave('experiences');
        }

        $candidates = $query->get();

        if ($candidates->isEmpty()) {
            $this->warn('Tidak ada kandidat yang ditemukan untuk diproses.');

            return self::SUCCESS;
        }

        $this->info("Memproses {$candidates->count()} kandidat...");

        foreach ($candidates as $candidate) {
            $this->line("Memproses Candidate ID {$candidate->id} - {$candidate->name}...");

            $cvDoc = $parser->getCandidateCvDocument($candidate);
            if (! $cvDoc && empty($candidate->name) && empty($candidate->email)) {
                $this->warn(" -> Dokumen CV untuk Candidate ID {$candidate->id} tidak ditemukan.");

                continue;
            }

            $parsedData = $parser->parseAllCandidateData($candidate, null, $forceHeuristic);
            $candidate = $parser->saveParsedDataToCandidate($candidate, $parsedData);

            $candidate->refresh();
            $eduCount = $candidate->educations()->count();
            $expCount = $candidate->experiences()->count();
            $skillCount = $candidate->skills()->count();

            $this->info(" -> Berhasil: {$eduCount} pendidikan, {$expCount} pengalaman, {$skillCount} keahlian. Lokasi: {$candidate->location}");

            // Hitung ulang skor untuk lamaran terkait
            foreach ($candidate->applications as $application) {
                $scoringResult = $scoring->evaluateAndScore($application);
                $jobTitle = $application->vacancy?->title ?? 'Tanpa Lowongan';
                $score = $scoringResult->percentage ?? 0;
                $this->info(" -> Skor Lamaran #{$application->id} ({$jobTitle}): {$score}%");
            }
        }

        $this->info('Selesai memproses seluruh kandidat.');

        return self::SUCCESS;
    }
}
