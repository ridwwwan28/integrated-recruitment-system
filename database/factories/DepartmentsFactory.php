<?php

namespace Database\Factories;

use App\Models\Departments;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class DepartmentsFactory extends Factory
{
    protected $model = Departments::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->word().' Department',
            'description' => $this->faker->sentence(),
            'created_by' => User::factory(),
        ];
    }
}
