<?php

namespace App\Filament\Resources\Applications\Pages;

use App\Filament\Resources\Applications\ApplicationsResource;
use App\Jobs\ParseAndScoreCvJob;
use App\Models\CandidateDocuments;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateApplications extends CreateRecord
{
    protected static string $resource = ApplicationsResource::class;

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
        if ($this->cvFilePath && $this->record->candidate_id) {
            CandidateDocuments::updateOrCreate(
                ['candidate_id' => $this->record->candidate_id, 'type' => 'cv'],
                [
                    'filename' => basename($this->cvFilePath),
                    'file_path' => $this->cvFilePath,
                ]
            );

            ParseAndScoreCvJob::dispatchSync($this->record->id);
        }
    }

    protected function getCreatedNotification(): ?Notification
    {
        $this->record->load('score');

        $message = 'Lamaran berhasil dibuat.';
        if ($this->record->score && $this->record->score->percentage !== null) {
            $message .= " CV Kandidat mendapat skor kesesuaian: {$this->record->score->percentage}%";
        }

        return Notification::make()
            ->success()
            ->title('Berhasil')
            ->body($message);
    }
}
