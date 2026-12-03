<?php

namespace Database\Factories;

use App\Models\Departments;
use App\Models\JobVacancies;
use Illuminate\Database\Eloquent\Factories\Factory;

class JobVacanciesFactory extends Factory
{
    protected $model = JobVacancies::class;

    public function definition(): array
    {
        return [
            'title' => $this->faker->jobTitle(),
            'department_id' => Departments::factory(),
            'is_active' => true,
        ];
    }

    /**
     * Menandai lowongan sebagai non-aktif.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_active' => false,
        ]);
    }
}
