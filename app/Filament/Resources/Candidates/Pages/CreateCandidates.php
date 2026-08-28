<?php

namespace App\Filament\Resources\Candidates\Pages;

use App\Filament\Resources\Candidates\CandidatesResource;
use App\Models\CandidateDocuments;
use Filament\Resources\Pages\CreateRecord;

class CreateCandidates extends CreateRecord
{
    protected static string $resource = CandidatesResource::class;

    protected ?string $cvFilePath = null;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (isset($data['cv_file'])) {
            $this->cvFilePath = $data['cv_file'];
            unset($data['cv_file']);
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        if ($this->cvFilePath) {
            CandidateDocuments::create([
                'candidate_id' => $this->record->id,
                'type' => 'cv',
                'filename' => basename($this->cvFilePath),
                'file_path' => $this->cvFilePath,
            ]);
        }
    }
}
