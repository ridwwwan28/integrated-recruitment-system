<?php

namespace App\Observers;

use App\Models\Candidates;
use App\Services\ScoringEngineService;

class CandidatesObserver
{
    /**
     * Handle the Candidates "updated" event.
     * Automatically recalculate scores for all active applications when candidate qualifications change.
     */
    public function updated(Candidates $candidate): void
    {
        $scoringEngine = app(ScoringEngineService::class);

        $candidate->loadMissing(['applications.vacancy', 'skills.skill']);

        foreach ($candidate->applications as $application) {
            $scoringEngine->evaluateAndScore($application);
        }
    }
}
