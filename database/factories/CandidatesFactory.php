<?php

namespace Database\Factories;

use App\Models\Candidates;
use Illuminate\Database\Eloquent\Factories\Factory;

class CandidatesFactory extends Factory
{
    protected $model = Candidates::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'phone' => $this->faker->phoneNumber(),
            'age' => $this->faker->numberBetween(20, 45),
            'location' => $this->faker->city(),
        ];
    }
}
