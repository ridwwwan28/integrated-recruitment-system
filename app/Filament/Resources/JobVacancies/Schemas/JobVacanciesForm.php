<?php

namespace App\Filament\Resources\JobVacancies\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class JobVacanciesForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Data Lowongan Pekerjaan')
                    ->schema([
                        TextInput::make('title')
                            ->label('Posisi')
                            ->required(),
                        Select::make('department_id')
                            ->label('Departemen')
                            ->relationship('department', 'name')
                            ->required(),
                        Toggle::make('is_active')
                            ->label('Status Lowongan Aktif')
                            ->helperText('Nonaktifkan jika lowongan ini sudah ditutup atau tidak lagi menerima pelamar.')
                            ->default(true)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
