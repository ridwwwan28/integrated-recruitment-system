<?php

namespace App\Models;

use App\Services\CvParserService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['candidate_id', 'degree', 'major', 'institution'])]
class CandidateEducations extends Model
{
    use HasFactory;

    /**
     * The relationships that should be touched on save.
     *
     * @var array<int, string>
     */
    protected $touches = ['candidate'];

    /**
     * Ensure degree is always normalized to Filament options.
     */
    protected function degree(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => CvParserService::normalizeDegree($value),
            set: fn (?string $value) => CvParserService::normalizeDegree($value),
        );
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidates::class, 'candidate_id');
    }
}
