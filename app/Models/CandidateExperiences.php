<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['candidate_id', 'company', 'position', 'start_date', 'end_date'])]
class CandidateExperiences extends Model
{
    //
}
