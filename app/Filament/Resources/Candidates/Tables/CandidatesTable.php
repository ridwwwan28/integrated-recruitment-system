<?php

namespace App\Filament\Resources\Candidates\Tables;

use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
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

                TextColumn::make('created_at')
                    ->label('Terdaftar Pada')
                    ->dateTime('d M Y, H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('documents'))
            ->recordActions([
                Action::make('download_cv')
                    ->label('Unduh CV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('primary')
                    ->visible(fn ($record) => $record->documents->whereIn('type', ['cv', 'CV'])->isNotEmpty())
                    ->action(function ($record) {
                        $cvDoc = $record->documents->whereIn('type', ['cv', 'CV'])->first()
                            ?? $record->documents->first();

                        if ($cvDoc && $cvDoc->file_path && Storage::disk('local')->exists($cvDoc->file_path)) {
                            return Storage::disk('local')->download($cvDoc->file_path, $cvDoc->filename ?? 'CV.pdf');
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
