<?php

namespace App\Jobs;

use App\Models\Applications;
use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ParseAndScoreCvJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $applicationId,
        public ?string $rawCvText = null
    ) {}

    public function handle(CvParserService $parser, ScoringEngineService $scoring): void
    {
        $application = Applications::find($this->applicationId);

        if (! $application) {
            return;
        }

        // 1. Ekstraksi data kandidat (informasi pribadi, pendidikan, pengalaman kerja, keahlian)
        try {
            if ($application->candidate) {
                $parsedData = $parser->parseAllCandidateData($application->candidate, $this->rawCvText);
                $parser->saveParsedDataToCandidate($application->candidate, $parsedData);
                $application->refresh();
            } else {
                $parser->parseAndExtractSkills($application, $this->rawCvText);
            }
        } catch (\Throwable $e) {
            Log::warning('ParseAndScoreCvJob: Gagal mengekstrak data CV untuk aplikasi #'.$this->applicationId.': '.$e->getMessage(), [
                'exception' => $e,
            ]);
        }

        // 2. Evaluasi dan simpan kalkulasi skor kriteria lamaran
        try {
            $scoring->evaluateAndScore($application);
        } catch (\Throwable $e) {
            Log::warning('ParseAndScoreCvJob: Gagal menghitung skor untuk aplikasi #'.$this->applicationId.': '.$e->getMessage(), [
                'exception' => $e,
            ]);
        }
    }
}
