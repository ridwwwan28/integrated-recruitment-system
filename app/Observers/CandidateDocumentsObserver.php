<?php

namespace App\Observers;

use App\Models\CandidateDocuments;
use Illuminate\Support\Facades\Storage;

class CandidateDocumentsObserver
{
    /**
     * Handle the CandidateDocuments "deleted" event.
     * Removes the physical file from storage to prevent orphan files.
     */
    public function deleted(CandidateDocuments $candidateDocuments): void
    {
        if ($candidateDocuments->file_path && Storage::disk('local')->exists($candidateDocuments->file_path)) {
            Storage::disk('local')->delete($candidateDocuments->file_path);
        }
    }

    /**
     * Handle the CandidateDocuments "force deleted" event.
     */
    public function forceDeleted(CandidateDocuments $candidateDocuments): void
    {
        $this->deleted($candidateDocuments);
    }
}
