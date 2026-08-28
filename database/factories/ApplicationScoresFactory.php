<?php

namespace Database\Factories;

use App\Models\Applications;
use App\Models\ApplicationScores;
use Illuminate\Database\Eloquent\Factories\Factory;

class ApplicationScoresFactory extends Factory
{
    protected $model = ApplicationScores::class;

    public function definition(): array
    {
        $max = $this->faker->randomElement([100, 150, 200]);
        $total = $this->faker->numberBetween(50, $max);

        return [
            'application_id' => Applications::factory(),
            'total_scores' => $total,
            'max_scores' => $max,
            'percentage' => round(($total / $max) * 100, 2),
        ];
    }
}
