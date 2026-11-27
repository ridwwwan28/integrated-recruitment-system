<?php

namespace App\Filament\Resources\Applications\Pages;

use App\Filament\Resources\Applications\ApplicationsResource;
use App\Jobs\ParseAndScoreCvJob;
use App\Models\CandidateDocuments;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Storage;

class CreateApplications extends CreateRecord
{
    protected static string $resource = ApplicationsResource::class;

    protected ?string $cvFilePath = null;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (empty($data['source'])) {
            $data['source'] = 'Direct';
        }

        if (isset($data['cv_file'])) {
            $cvFilePath = is_array($data['cv_file']) ? array_values($data['cv_file'])[0] ?? null : $data['cv_file'];

            if ($cvFilePath && str_starts_with($cvFilePath, 'livewire-tmp/')) {
                $newPath = 'cvs/'.basename($cvFilePath);
                if (Storage::disk('local')->exists($cvFilePath)) {
                    Storage::disk('local')->move($cvFilePath, $newPath);
                }
                $cvFilePath = $newPath;
            }

            $this->cvFilePath = $cvFilePath;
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
