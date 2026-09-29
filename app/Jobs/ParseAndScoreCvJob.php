<?php

namespace App\Jobs;

use App\Models\Applications;
use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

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

        // 1. Extract all candidate data (personal info, educations, experiences, skills)
        if ($application->candidate) {
            $parsedData = $parser->parseAllCandidateData($application->candidate, $this->rawCvText);
            $parser->saveParsedDataToCandidate($application->candidate, $parsedData);
        } else {
            $parser->parseAndExtractSkills($application, $this->rawCvText);
        }

        // 2. Evaluate and store scores
        $scoring->evaluateAndScore($application);
    }
}
