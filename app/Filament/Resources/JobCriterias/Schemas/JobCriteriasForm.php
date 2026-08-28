<?php

namespace App\Filament\Resources\JobCriterias\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class JobCriteriasForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('job_vacancy_id')
                    ->label('Lowongan Pekerjaan')
                    ->relationship('vacancy', 'title')
                    ->searchable()
                    ->required(),
                TextInput::make('criteria')
                    ->label('Kriteria Penilaian')
                    ->required(),
                TextInput::make('point')
                    ->label('Bobot Poin')
                    ->required()
                    ->numeric(),
                Toggle::make('required')
                    ->label('Mandatory (Wajib)'),
            ]);
    }
}
