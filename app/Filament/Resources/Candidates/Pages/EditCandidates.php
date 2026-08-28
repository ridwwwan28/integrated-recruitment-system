<?php

namespace App\Filament\Resources\Candidates\Pages;

use App\Filament\Resources\Candidates\CandidatesResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCandidates extends EditRecord
{
    protected static string $resource = CandidatesResource::class;

    protected ?string $cvFilePath = null;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $cvDoc = $this->record->documents()->whereIn('type', ['cv', 'CV'])->first()
            ?? $this->record->documents()->first();

        if ($cvDoc) {
            $data['cv_file'] = $cvDoc->file_path;
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('cv_file', $data)) {
            $this->cvFilePath = $data['cv_file'];
            unset($data['cv_file']);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->cvFilePath) {
            $this->record->documents()->updateOrCreate(
                ['candidate_id' => $this->record->id, 'type' => 'cv'],
                [
                    'filename' => basename($this->cvFilePath),
                    'file_path' => $this->cvFilePath,
                ]
            );
        }
    }
}
