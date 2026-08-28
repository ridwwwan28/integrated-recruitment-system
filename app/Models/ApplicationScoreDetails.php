<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['application_score_id', 'criteria_id', 'score', 'max_score'])]
class ApplicationScoreDetails extends Model
{
    use HasFactory;

    public function score(): BelongsTo
    {
        return $this->belongsTo(ApplicationScores::class, 'application_score_id');
    }

    public function criteria(): BelongsTo
    {
        return $this->belongsTo(JobCriterias::class, 'criteria_id');
    }
}
