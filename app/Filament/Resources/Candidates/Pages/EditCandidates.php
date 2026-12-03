<?php

namespace App\Filament\Resources\Candidates\Pages;

use App\Filament\Resources\Candidates\CandidatesResource;
use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;

class EditCandidates extends EditRecord
{
    protected static string $resource = CandidatesResource::class;

    protected ?string $cvFilePath = null;

    /** @var array<string, mixed>|null */
    public ?array $pendingParsedData = null;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('parseCv')
                ->label('Parse Ulang CV')
                ->icon(Heroicon::OutlinedListBullet)
                ->color('warning')
                ->modalHeading('Preview Data Hasil Parse CV')
                ->modalDescription('Data berikut akan digunakan untuk memperbarui profil kandidat. Tinjau sebelum menyimpan.')
                ->modalSubmitActionLabel('Simpan ke Database')
                ->modalCancelActionLabel('Batal')
                ->mountUsing(function (array &$arguments) {
                    $candidate = $this->getRecord();

                    // Persist any newly uploaded CV file from the form
                    $cvFilePath = $this->data['cv_file'] ?? null;
                    if (is_array($cvFilePath)) {
                        $cvFilePath = array_values($cvFilePath)[0] ?? null;
                    }

                    if ($cvFilePath && Storage::disk('local')->exists($cvFilePath)) {
                        $candidate->documents()->updateOrCreate(
                            ['candidate_id' => $candidate->id, 'type' => 'cv'],
                            [
                                'filename' => basename($cvFilePath),
                                'file_path' => $cvFilePath,
                            ]
                        );
                    }

                    $cvDoc = $candidate->documents()->whereIn('type', ['cv', 'CV'])->first()
                        ?? $candidate->documents()->first();

                    $disk = ($cvDoc && $cvDoc->file_path)
                        ? (Storage::disk('local')->exists($cvDoc->file_path) ? 'local' : (Storage::disk('public')->exists($cvDoc->file_path) ? 'public' : null))
                        : null;

                    if (! $disk) {
                        Notification::make()
                            ->title('Berkas CV tidak ditemukan')
                            ->body('Silakan upload berkas CV terlebih dahulu lalu coba kembali.')
                            ->danger()
                            ->send();

                        $this->halt();

                        return;
                    }

                    try {
                        $parser = app(CvParserService::class);
                        $this->pendingParsedData = $parser->parseAllCandidateData($candidate);
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Gagal mengekstrak CV')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        $this->halt();
                    }
                })
                ->modalContent(function () {
                    $data = $this->pendingParsedData;

                    if (! $data) {
                        return view('filament.candidates.cv-parse-empty');
                    }

                    return view('filament.candidates.cv-parse-preview', ['data' => $data]);
                })
                ->action(function (CvParserService $parser, ScoringEngineService $scoring): void {
                    if (! $this->pendingParsedData) {
                        Notification::make()
                            ->title('Tidak ada data untuk disimpan')
                            ->warning()
                            ->send();

                        return;
                    }

                    $candidate = $this->getRecord();
                    $originalId = $candidate->id;

                    $savedCandidate = $parser->saveParsedDataToCandidate($candidate, $this->pendingParsedData);

                    foreach ($savedCandidate->applications as $app) {
                        $scoring->evaluateAndScore($app);
                    }

                    $expCount = count($this->pendingParsedData['experiences'] ?? []);
                    $eduCount = count($this->pendingParsedData['educations'] ?? []);
                    $skillCount = count($this->pendingParsedData['skills'] ?? []);

                    $this->pendingParsedData = null;

                    if ($savedCandidate->id !== $originalId) {
                        Notification::make()
                            ->title('Kandidat Digabungkan & CV Disimpan')
                            ->body("Email CV cocok dengan kandidat yang sudah ada ({$savedCandidate->name}). Lamaran digabungkan bersama {$eduCount} pendidikan, {$expCount} pengalaman, dan {$skillCount} keahlian.")
                            ->success()
                            ->send();

                        $this->redirect(CandidatesResource::getUrl('edit', ['record' => $savedCandidate]));

                        return;
                    }

                    $this->fillForm();

                    Notification::make()
                        ->title('Ekstraksi CV Berhasil')
                        ->body("Berhasil menyimpan {$eduCount} pendidikan, {$expCount} pengalaman, dan {$skillCount} keahlian.")
                        ->success()
                        ->send();
                }),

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
