<?php

namespace Database\Factories;

use App\Models\CandidateDocuments;
use App\Models\Candidates;
use Illuminate\Database\Eloquent\Factories\Factory;

class CandidateDocumentsFactory extends Factory
{
    protected $model = CandidateDocuments::class;

    public function definition(): array
    {
        return [
            'candidate_id' => Candidates::factory(),
            'type' => 'cv',
            'filename' => $this->faker->word().'_CV.pdf',
            'file_path' => 'cvs/'.$this->faker->uuid().'.pdf',
        ];
    }
}
