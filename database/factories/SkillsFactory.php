<?php

namespace Database\Factories;

use App\Models\Skills;
use Illuminate\Database\Eloquent\Factories\Factory;

class SkillsFactory extends Factory
{
    protected $model = Skills::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->randomElement([
                'PHP', 'Laravel', 'Vue.js', 'React', 'Tailwind CSS',
                'MySQL', 'PostgreSQL', 'SQLite', 'Docker', 'Git',
                'Node.js', 'TypeScript', 'REST API', 'GraphQL', 'AWS',
            ]),
            'description' => $this->faker->sentence(),
        ];
    }
}
