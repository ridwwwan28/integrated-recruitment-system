<?php

namespace Database\Factories;

use App\Models\CandidateExperiences;
use App\Models\Candidates;
use Illuminate\Database\Eloquent\Factories\Factory;

class CandidateExperiencesFactory extends Factory
{
    protected $model = CandidateExperiences::class;

    public function definition(): array
    {
        return [
            'candidate_id' => Candidates::factory(),
            'company' => 'PT '.$this->faker->company(),
            'position' => $this->faker->jobTitle(),
            'start_date' => '2021-01',
            'end_date' => '2023-12',
        ];
    }
}
