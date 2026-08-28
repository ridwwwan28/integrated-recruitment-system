<?php

namespace App\Filament\Resources\Applications\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;

class ApplicationsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('candidate_id')
                    ->label('Kandidat')
                    ->relationship('candidate', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),

                Select::make('job_vacant_id')
                    ->label('Lowongan Pekerjaan')
                    ->relationship('vacancy', 'title')
                    ->searchable()
                    ->preload()
                    ->required(),

                Select::make('status')
                    ->label('Status Lamaran')
                    ->options([
                        'applied' => 'Applied',
                        'screened' => 'Screened',
                        'interview' => 'Interview',
                        'hired' => 'Hired',
                        'rejected' => 'Rejected',
                    ])
                    ->required(),

                FileUpload::make('cv_file')
                    ->label('Upload / Ganti Berkas CV Kandidat')
                    ->disk('local')
                    ->directory('cvs')
                    ->acceptedFileTypes([
                        'application/pdf',
                        'application/msword',
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        'text/plain',
                    ])
                    ->maxSize(10240)
                    ->downloadable()
                    ->previewable()
                    ->columnSpanFull(),
            ]);
    }
}
