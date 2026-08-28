<?php

namespace Database\Factories;

use App\Models\ApplicationScoreDetails;
use App\Models\ApplicationScores;
use App\Models\JobCriterias;
use Illuminate\Database\Eloquent\Factories\Factory;

class ApplicationScoreDetailsFactory extends Factory
{
    protected $model = ApplicationScoreDetails::class;

    public function definition(): array
    {
        $max = $this->faker->randomElement([10, 20, 30]);

        return [
            'application_score_id' => ApplicationScores::factory(),
            'criteria_id' => JobCriterias::factory(),
            'score' => $this->faker->numberBetween(0, $max),
            'max_score' => $max,
        ];
    }
}
