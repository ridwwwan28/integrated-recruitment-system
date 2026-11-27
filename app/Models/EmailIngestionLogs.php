<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'message_id',
    'message_uid',
    'account',
    'folder',
    'sender',
    'subject',
    'candidate_email',
    'status',
    'reason',
    'application_id',
])]
class EmailIngestionLogs extends Model
{
    use HasFactory;

    public function application(): BelongsTo
    {
        return $this->belongsTo(Applications::class, 'application_id');
    }
}
