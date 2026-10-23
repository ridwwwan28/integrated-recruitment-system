<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['candidate_id', 'job_vacant_id', 'status', 'source'])]
class Applications extends Model
{
    use HasFactory;

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidates::class, 'candidate_id');
    }

    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(JobVacancies::class, 'job_vacant_id');
    }

    public function score(): HasOne
    {
        return $this->hasOne(ApplicationScores::class, 'application_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(ApplicationHistories::class, 'application_id');
    }
}
