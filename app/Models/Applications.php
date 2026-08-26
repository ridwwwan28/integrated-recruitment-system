<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['candidate_id', 'job_vacant_id', 'status'])]
class Applications extends Model
{
    //
}
