<?php

namespace App\Filament\Resources\Candidates\Pages;

use App\Filament\Resources\Candidates\CandidatesResource;
use App\Models\CandidateDocuments;
use App\Services\CvParserService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Storage;

class CreateCandidates extends CreateRecord
{
    protected static string $resource = CandidatesResource::class;

    protected ?string $cvFilePath = null;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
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
        if (! $this->cvFilePath) {
            return;
        }

        $candidate = $this->record;

        $cvDoc = CandidateDocuments::create([
            'candidate_id' => $candidate->id,
            'type' => 'cv',
            'filename' => basename($this->cvFilePath),
            'file_path' => $this->cvFilePath,
        ]);

        $parser = app(CvParserService::class);
        $parsedData = $parser->parseAllCandidateData($candidate);
        $parser->saveParsedDataToCandidate($candidate, $parsedData);

        $expCount = count($parsedData['experiences'] ?? []);
        $eduCount = count($parsedData['educations'] ?? []);
        $skillCount = count($parsedData['skills'] ?? []);

        Notification::make()
            ->title('CV Berhasil Diparse')
            ->body("Berhasil mengekstrak {$eduCount} pendidikan, {$expCount} pengalaman, dan {$skillCount} keahlian dari CV.")
            ->success()
            ->send();
    }
}
