<?php

namespace Database\Factories;

use App\Models\CandidateEducations;
use App\Models\Candidates;
use Illuminate\Database\Eloquent\Factories\Factory;

class CandidateEducationsFactory extends Factory
{
    protected $model = CandidateEducations::class;

    public function definition(): array
    {
        return [
            'candidate_id' => Candidates::factory(),
            'degree' => $this->faker->randomElement(['SMA/SMK', 'D3', 'S1', 'S2']),
            'major' => $this->faker->randomElement(['Teknik Informatika', 'Sistem Informasi', 'Manajemen', 'Ilmu Komputer']),
            'institution' => $this->faker->company().' University',
        ];
    }
}
