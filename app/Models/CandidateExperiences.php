<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['candidate_id', 'company', 'position', 'start_date', 'end_date'])]
class CandidateExperiences extends Model
{
    use HasFactory;

    /**
     * The relationships that should be touched on save.
     *
     * @var array<int, string>
     */
    protected $touches = ['candidate'];

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidates::class, 'candidate_id');
    }
}
