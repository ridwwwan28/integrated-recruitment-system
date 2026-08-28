<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['application_id', 'status', 'notes'])]
class ApplicationHistories extends Model
{
    use HasFactory;

    public function application(): BelongsTo
    {
        return $this->belongsTo(Applications::class, 'application_id');
    }
}
