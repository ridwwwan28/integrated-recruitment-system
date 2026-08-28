<?php

namespace App\Filament\Resources\JobCriterias\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class JobCriteriasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('vacancy.title')
                    ->label('Lowongan Pekerjaan')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('criteria')
                    ->label('Kriteria')
                    ->searchable(),
                TextColumn::make('point')
                    ->label('Bobot Poin')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('required')
                    ->label('Wajib')
                    ->boolean(),
                TextColumn::make('created_at')
                    ->label('Dibuat Pada')
                    ->dateTime('d M Y, H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('job_vacancy_id')
                    ->label('Lowongan Pekerjaan')
                    ->relationship('vacancy', 'title'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
