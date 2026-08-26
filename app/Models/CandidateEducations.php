<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['candidate_id', 'degree', 'major', 'institution'])]
class CandidateEducations extends Model
{
    //
}
