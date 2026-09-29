<?php

namespace App\Filament\Resources\JobVacancies\RelationManagers;

use Filament\Actions\AssociateAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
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

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('criteria')
                    ->required(),
                TextInput::make('point')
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
                    ->searchable(),
                TextColumn::make('point')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('required')
                    ->boolean(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make(),
                AssociateAction::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DissociateAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DissociateBulkAction::make(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
