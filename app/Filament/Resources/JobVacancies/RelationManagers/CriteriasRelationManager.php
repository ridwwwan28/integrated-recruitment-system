<?php

namespace App\Filament\Resources\JobVacancies\RelationManagers;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class CriteriasRelationManager extends RelationManager
{
    protected static string $relationship = 'criterias';

    protected static ?string $title = 'Kriteria Penilaian';

    protected static ?string $modelLabel = 'Kriteria';

    protected static ?string $pluralModelLabel = 'Kriteria';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('criteria')
                    ->label('Kriteria Penilaian')
                    ->required(),
                TextInput::make('point')
                    ->label('Bobot Poin')
                    ->required()
                    ->numeric()
                    ->maxValue(function (?Model $record) {
                        $currentTotal = $this->getOwnerRecord()->criterias()->sum('point');
                        $currentPoint = $record ? $record->point : 0;

                        return 100 - $currentTotal + $currentPoint;
                    })
                    ->hint(function (?Model $record) {
                        $currentTotal = $this->getOwnerRecord()->criterias()->sum('point');
                        $currentPoint = $record ? $record->point : 0;
                        $remaining = 100 - $currentTotal + $currentPoint;

                        return "Maksimal yang bisa diisi: {$remaining}";
                    }),
                Toggle::make('required')
                    ->label('Wajib (Mandatory)')
                    ->required(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('criteria')
            ->description(function () {
                $totalPoints = $this->getOwnerRecord()->criterias()->sum('point');
                $remaining = max(0, 100 - $totalPoints);

                return "Sisa bobot poin yang bisa ditambahkan: {$remaining} dari maksimal 100 poin.";
            })
            ->columns([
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
                TextColumn::make('updated_at')
                    ->label('Diperbarui Pada')
                    ->dateTime('d M Y, H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Tambah Kriteria'),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Ubah'),
                DeleteAction::make()
                    ->label('Hapus'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label('Hapus Terpilih'),
                ]),
            ]);
    }
}
