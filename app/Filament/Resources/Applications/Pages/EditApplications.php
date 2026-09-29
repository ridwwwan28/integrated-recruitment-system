<?php

namespace App\Filament\Resources\Applications\Pages;

use App\Filament\Resources\Applications\ApplicationsResource;
use App\Jobs\ParseAndScoreCvJob;
use App\Models\CandidateDocuments;
use App\Services\ScoringEngineService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;

class EditApplications extends EditRecord
{
    protected static string $resource = ApplicationsResource::class;

    protected ?string $cvFilePath = null;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('recalculateScore')
                ->label('Hitung Ulang Skor')
                ->icon(Heroicon::OutlinedCalculator)
                ->color('info')
                ->action(function (ScoringEngineService $scoring): void {
                    $score = $scoring->evaluateAndScore($this->record);
                    $this->fillForm();

                    Notification::make()
                        ->title('Skor Berhasil Dihitung Ulang')
                        ->body("Skor kesesuaian lamaran terbaru: {$score->percentage}%")
                        ->success()
                        ->send();
                }),

            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (! empty($data['candidate_id'])) {
            $cvDoc = CandidateDocuments::where('candidate_id', $data['candidate_id'])
                ->whereIn('type', ['cv', 'CV'])
                ->first();

            if ($cvDoc) {
                $data['cv_file'] = $cvDoc->file_path;
            }
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('cv_file', $data)) {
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

    protected function afterSave(): void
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

    protected function getSavedNotification(): ?Notification
    {
        $this->record->load('score');

        $message = 'Perubahan lamaran berhasil disimpan.';
        if ($this->record->score && $this->record->score->percentage !== null) {
            $message .= " Skor kesesuaian CV saat ini: {$this->record->score->percentage}%";
        }

        return Notification::make()
            ->success()
            ->title('Berhasil')
            ->body($message);
    }
}
