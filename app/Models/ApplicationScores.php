<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['application_id', 'total_scores', 'max_scores', 'percentage'])]
class ApplicationScores extends Model
{
    use HasFactory;

    public function application(): BelongsTo
    {
        return $this->belongsTo(Applications::class, 'application_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(ApplicationScoreDetails::class, 'application_score_id');
    }
}
