<?php

namespace Database\Factories;

use App\Models\ApplicationHistories;
use App\Models\Applications;
use Illuminate\Database\Eloquent\Factories\Factory;

class ApplicationHistoriesFactory extends Factory
{
    protected $model = ApplicationHistories::class;

    public function definition(): array
    {
        $status = $this->faker->randomElement(['applied', 'screened', 'interview', 'hired', 'rejected']);

        return [
            'application_id' => Applications::factory(),
            'status' => $status,
            'notes' => $this->faker->sentence(),
        ];
    }
}
