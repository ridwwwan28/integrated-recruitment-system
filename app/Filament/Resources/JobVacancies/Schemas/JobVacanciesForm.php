<?php

namespace App\Filament\Resources\JobVacancies\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class JobVacanciesForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->required(),
                Select::make('department_id')
                    ->relationship('department', 'name')
                    ->required(),
            ]);
    }
}
