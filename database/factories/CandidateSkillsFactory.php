<?php

namespace Database\Factories;

use App\Models\Candidates;
use App\Models\CandidateSkills;
use App\Models\Skills;
use Illuminate\Database\Eloquent\Factories\Factory;

class CandidateSkillsFactory extends Factory
{
    protected $model = CandidateSkills::class;

    public function definition(): array
    {
        return [
            'candidate_id' => Candidates::factory(),
            'skill_id' => Skills::factory(),
            'year_experience' => $this->faker->numberBetween(1, 10),
        ];
    }
}
