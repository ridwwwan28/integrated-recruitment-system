<?php

namespace App\Filament\Resources\Candidates\Tables;

use App\Services\CvParserService;
use App\Services\ScoringEngineService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

class CandidatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Kandidat')
                    ->description(fn ($record) => $record->email)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('phone')
                    ->label('Telepon')
                    ->searchable(),

                TextColumn::make('location')
                    ->label('Lokasi')
                    ->searchable()
                    ->sortable(),

                IconColumn::make('has_cv')
                    ->label('Status CV')
                    ->boolean()
                    ->state(fn ($record): bool => $record->documents->whereIn('type', ['cv', 'CV'])->isNotEmpty())
                    ->trueIcon(Heroicon::OutlinedDocumentText)
                    ->falseIcon(Heroicon::OutlinedDocumentText)
                    ->trueColor('success')
                    ->falseColor('gray'),

                TextColumn::make('parse_status')
                    ->label('Status Parsing')
                    ->badge()
                    ->state(function ($record): string {
                        $hasCv = $record->documents->whereIn('type', ['cv', 'CV'])->isNotEmpty();

                        if (! $hasCv) {
                            return 'Belum ada CV';
                        }

                        $hasEducations = $record->educations->isNotEmpty();
                        $hasExperiences = $record->experiences->isNotEmpty();
                        $hasSkills = $record->skills->isNotEmpty();

                        if ($hasEducations || $hasExperiences || $hasSkills) {
                            return 'Terparse';
                        }

                        return 'Belum diparse';
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Terparse' => 'success',
                        'Belum diparse' => 'warning',
                        default => 'danger',
                    }),

                TextColumn::make('created_at')
                    ->label('Terdaftar Pada')
                    ->dateTime('d M Y, H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['documents', 'educations', 'experiences', 'skills']))
            ->recordActions([
                Action::make('upload_parse_cv')
                    ->label('Upload & Parse CV')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->color('info')
                    ->modalHeading('Upload & Parse CV Kandidat')
                    ->modalDescription('Upload berkas CV untuk langsung diekstrak datanya ke profil kandidat.')
                    ->modalSubmitActionLabel('Upload & Parse')
                    ->form([
                        FileUpload::make('cv_file')
                            ->label('Berkas CV')
                            ->disk('local')
                            ->directory('cvs')
                            ->acceptedFileTypes([
                                'application/pdf',
                                'application/msword',
                                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                'text/plain',
                            ])
                            ->maxSize(10240)
                            ->required(),
                    ])
                    ->action(function (array $data, $record, CvParserService $parser, ScoringEngineService $scoring): void {
                        $cvFilePath = $data['cv_file'];

                        $record->documents()->updateOrCreate(
                            ['candidate_id' => $record->id, 'type' => 'cv'],
                            [
                                'filename' => basename($cvFilePath),
                                'file_path' => $cvFilePath,
                            ]
                        );

                        $parsedData = $parser->parseAllCandidateData($record);
                        $record = $parser->saveParsedDataToCandidate($record, $parsedData);

                        foreach ($record->applications as $app) {
                            $scoring->evaluateAndScore($app);
                        }

                        $expCount = count($parsedData['experiences'] ?? []);
                        $eduCount = count($parsedData['educations'] ?? []);
                        $skillCount = count($parsedData['skills'] ?? []);

                        Notification::make()
                            ->title('CV Berhasil Diparse')
                            ->body("Berhasil mengekstrak {$eduCount} pendidikan, {$expCount} pengalaman, dan {$skillCount} keahlian.")
                            ->success()
                            ->send();
                    }),

                Action::make('download_cv')
                    ->label('Unduh CV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('primary')
                    ->visible(fn ($record) => $record->documents->whereIn('type', ['cv', 'CV'])->isNotEmpty())
                    ->action(function ($record) {
                        $cvDoc = $record->documents->whereIn('type', ['cv', 'CV'])->first()
                            ?? $record->documents->first();

                        if ($cvDoc && $cvDoc->file_path) {
                            $disk = Storage::disk('local')->exists($cvDoc->file_path) ? 'local' : (Storage::disk('public')->exists($cvDoc->file_path) ? 'public' : null);

                            if ($disk) {
                                return Storage::disk($disk)->download($cvDoc->file_path, $cvDoc->filename ?? 'CV.pdf');
                            }
                        }

                        Notification::make()
                            ->title('File CV tidak ditemukan di storage.')
                            ->danger()
                            ->send();
                    }),

                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
