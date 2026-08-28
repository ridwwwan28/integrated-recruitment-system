<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'email', 'phone', 'age', 'location'])]
class Candidates extends Model
{
    use HasFactory;

    public function applications(): HasMany
    {
        return $this->hasMany(Applications::class, 'candidate_id');
    }

    public function skills(): HasMany
    {
        return $this->hasMany(CandidateSkills::class, 'candidate_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CandidateDocuments::class, 'candidate_id');
    }

    public function educations(): HasMany
    {
        return $this->hasMany(CandidateEducations::class, 'candidate_id');
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(CandidateExperiences::class, 'candidate_id');
    }
}
