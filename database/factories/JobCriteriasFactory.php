<?php

namespace Database\Factories;

use App\Models\JobCriterias;
use App\Models\JobVacancies;
use Illuminate\Database\Eloquent\Factories\Factory;

class JobCriteriasFactory extends Factory
{
    protected $model = JobCriterias::class;

    public function definition(): array
    {
        return [
            'job_vacancy_id' => JobVacancies::factory(),
            'criteria' => $this->faker->randomElement([
                'Pengalaman kerja minimal 3 tahun',
                'Menguasai framework Laravel',
                'Pendidikan minimal S1 Teknik Informatika',
                'Menguasai database MySQL / PostgreSQL',
                'Dapat berkomunikasi dalam Bahasa Inggris dengan baik',
            ]),
            'point' => $this->faker->randomElement([10, 20, 30, 40, 50]),
            'required' => $this->faker->boolean(),
        ];
    }
}
