<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['candidate_id', 'type', 'filename', 'file_path'])]
class CandidateDocuments extends Model
{
    //
}
