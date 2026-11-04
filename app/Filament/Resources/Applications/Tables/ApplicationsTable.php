<?php

namespace App\Filament\Resources\Applications\Tables;

use App\Services\ScoringEngineService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

class ApplicationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('candidate.name')
                    ->label('Nama Kandidat')
                    ->description(fn ($record) => $record->candidate?->email)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('vacancy.title')
                    ->label('Lowongan Pekerjaan')
                    ->placeholder('Tidak Sesuai (0)')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('score.percentage')
                    ->label('Skor CV')
                    ->formatStateUsing(fn ($state) => $state !== null ? "{$state}%" : 'Belum Di-skor')
                    ->badge()
                    ->color(fn ($state): string => match (true) {
                        $state >= 80 => 'success',
                        $state >= 60 => 'warning',
                        $state > 0 => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status Lamaran')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'applied' => 'info',
                        'screened' => 'primary',
                        'interview' => 'warning',
                        'hired' => 'success',
                        'rejected' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('source')
                    ->label('Sumber')
                    ->badge()
                    ->color('gray')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Tanggal Melamar')
                    ->dateTime('d M Y, H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['candidate.documents', 'vacancy', 'score']))
            ->filters([
                SelectFilter::make('job_vacant_id')
                    ->label('Lowongan Pekerjaan')
                    ->relationship('vacancy', 'title'),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'applied' => 'Applied',
                        'screened' => 'Screened',
                        'interview' => 'Interview',
                        'hired' => 'Hired',
                        'rejected' => 'Rejected',
                    ]),
            ])
            ->actions([
                Action::make('download_cv')
                    ->label('Unduh CV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('primary')
                    ->visible(fn ($record) => $record->candidate?->documents
                        ->whereIn('type', ['cv', 'CV'])->isNotEmpty())
                    ->action(function ($record) {
                        $cvDoc = $record->candidate?->documents
                            ->whereIn('type', ['cv', 'CV'])->first()
                            ?? $record->candidate?->documents->first();

                        if ($cvDoc && $cvDoc->file_path && Storage::disk('local')->exists($cvDoc->file_path)) {
                            return Storage::disk('local')->download($cvDoc->file_path, $cvDoc->filename ?? 'CV.pdf');
                        }

                        Notification::make()
                            ->title('File CV tidak ditemukan di storage.')
                            ->danger()
                            ->send();
                    }),

                Action::make('recalculate_score')
                    ->label('Hitung Ulang Skor')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->color('info')
                    ->action(function ($record): void {
                        $scoring = app(ScoringEngineService::class);
                        $score = $scoring->evaluateAndScore($record);

                        Notification::make()
                            ->title('Skor Berhasil Dihitung Ulang')
                            ->body("Skor kesesuaian lamaran {$record->candidate?->name}: {$score->percentage}%")
                            ->success()
                            ->send();
                    }),

                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
