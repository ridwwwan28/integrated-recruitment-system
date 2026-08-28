<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['job_vacancy_id', 'criteria', 'point', 'required'])]
class JobCriterias extends Model
{
    use HasFactory;

    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(JobVacancies::class, 'job_vacancy_id');
    }

    public function scoreDetails(): HasMany
    {
        return $this->hasMany(ApplicationScoreDetails::class, 'criteria_id');
    }
}
