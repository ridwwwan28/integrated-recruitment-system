<?php

namespace App\Observers;

use App\Models\CandidateSkills;
use App\Services\ScoringEngineService;

class CandidateSkillsObserver
{
    /**
     * Handle the CandidateSkills "saved" event.
     */
    public function saved(CandidateSkills $candidateSkill): void
    {
        $this->recalculateScores($candidateSkill);
    }

    /**
     * Handle the CandidateSkills "deleted" event.
     */
    public function deleted(CandidateSkills $candidateSkill): void
    {
        $this->recalculateScores($candidateSkill);
    }

    /**
     * Recalculate scores for all applications of the affected candidate.
     */
    protected function recalculateScores(CandidateSkills $candidateSkill): void
    {
        $candidate = $candidateSkill->candidate;

        if (! $candidate) {
            return;
        }

        $scoringEngine = app(ScoringEngineService::class);
        $candidate->loadMissing('applications');

        foreach ($candidate->applications as $application) {
            $scoringEngine->evaluateAndScore($application);
        }
    }
}
