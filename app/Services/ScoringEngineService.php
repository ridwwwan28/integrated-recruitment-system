<?php

namespace App\Services;

use App\Models\Applications;
use App\Models\ApplicationScoreDetails;
use App\Models\ApplicationScores;
use App\Models\JobCriterias;

class ScoringEngineService
{
    /**
     * Evaluate candidate skills against job criterias and store application scores.
     */
    public function evaluateAndScore(Applications $application): ApplicationScores
    {
        $candidate = $application->candidate;
        $criterias = JobCriterias::where('job_vacancy_id', $application->job_vacant_id)->get();

        $candidateSkills = $candidate
            ? $candidate->skills()->with('skill')->get()->pluck('skill.name')->filter()->toArray()
            : [];

        $totalScores = 0;
        $maxScores = 0;
        $criteriaDetails = [];

        foreach ($criterias as $criteria) {
            $maxScore = $criteria->point;
            $maxScores += $maxScore;
            $scoreObtained = 0;

            $criteriaText = strtolower($criteria->criteria);
            $isMatched = false;

            // Check if criteria matches any of the candidate's skills
            foreach ($candidateSkills as $skillName) {
                if (str_contains($criteriaText, strtolower($skillName))) {
                    $isMatched = true;
                    break;
                }
            }

            // Fallback: If no candidate skills assigned or generic criteria, grant score if not strictly failing
            if (! $isMatched && empty($candidateSkills) && ! $criteria->required) {
                $scoreObtained = (int) round($maxScore * 0.5);
            } elseif ($isMatched) {
                $scoreObtained = $maxScore;
            } else {
                $scoreObtained = $criteria->required ? 0 : (int) round($maxScore * 0.5);
            }

            $totalScores += $scoreObtained;

            $criteriaDetails[] = [
                'criteria_id' => $criteria->id,
                'score' => $scoreObtained,
                'max_score' => $maxScore,
            ];
        }

        $percentage = $maxScores > 0 ? round(($totalScores / $maxScores) * 100, 2) : 0;

        $applicationScore = ApplicationScores::updateOrCreate(
            ['application_id' => $application->id],
            [
                'total_scores' => $totalScores,
                'max_scores' => $maxScores,
                'percentage' => $percentage,
            ]
        );

        foreach ($criteriaDetails as $detail) {
            ApplicationScoreDetails::updateOrCreate(
                [
                    'application_score_id' => $applicationScore->id,
                    'criteria_id' => $detail['criteria_id'],
                ],
                [
                    'score' => $detail['score'],
                    'max_score' => $detail['max_score'],
                ]
            );
        }

        return $applicationScore;
    }
}
