<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['title', 'department_id'])]
class JobVacancies extends Model
{
    use HasFactory;

    public function department(): BelongsTo
    {
        return $this->belongsTo(Departments::class, 'department_id');
    }

    public function criterias(): HasMany
    {
        return $this->hasMany(JobCriterias::class, 'job_vacancy_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Applications::class, 'job_vacant_id');
    }
}
