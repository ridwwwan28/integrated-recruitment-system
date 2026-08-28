<?php

namespace Database\Factories;

use App\Models\Applications;
use App\Models\Candidates;
use App\Models\JobVacancies;
use Illuminate\Database\Eloquent\Factories\Factory;

class ApplicationsFactory extends Factory
{
    protected $model = Applications::class;

    public function definition(): array
    {
        return [
            'candidate_id' => Candidates::factory(),
            'job_vacant_id' => JobVacancies::factory(),
            'status' => $this->faker->randomElement(['applied', 'screened', 'interview', 'hired', 'rejected']),
        ];
    }
}
