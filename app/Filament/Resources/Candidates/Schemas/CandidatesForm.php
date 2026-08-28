<?php

namespace App\Filament\Resources\Candidates\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CandidatesForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Kandidat')
                    ->description('Lengkapi data diri kandidat berikut ini.')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Lengkap')
                            ->placeholder('Contoh: Agus Dwi Saputra')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('email')
                            ->label('Alamat Email')
                            ->placeholder('contoh@email.com')
                            ->email()
                            ->required()
                            ->maxLength(255),

                        TextInput::make('phone')
                            ->label('Nomor Telepon')
                            ->placeholder('081234567890')
                            ->tel()
                            ->maxLength(50),

                        TextInput::make('age')
                            ->label('Usia (Tahun)')
                            ->numeric()
                            ->minValue(17)
                            ->maxValue(99),

                        TextInput::make('location')
                            ->label('Lokasi / Domisili')
                            ->placeholder('Contoh: Jakarta Selatan')
                            ->maxLength(255),
                    ])
                    ->columns(2),

                Section::make('Dokumen CV')
                    ->description('Unggah berkas CV terbaru milik kandidat (PDF, DOC, DOCX, TXT).')
                    ->schema([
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
                            ->downloadable()
                            ->previewable()
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
