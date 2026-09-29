<?php

namespace App\Filament\Resources\Candidates\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class CandidatesForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('CandidateDetails')
                    ->tabs([
                        Tab::make('Data Diri & Berkas')
                            ->icon(Heroicon::OutlinedUser)
                            ->schema([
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
                                            ->required()
                                            ->maxLength(50),

                                        TextInput::make('age')
                                            ->label('Usia (Tahun)')
                                            ->numeric()
                                            ->minValue(17)
                                            ->required()
                                            ->maxValue(99),

                                        TextInput::make('location')
                                            ->label('Lokasi / Domisili')
                                            ->placeholder('Contoh: Jakarta Selatan')
                                            ->required()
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
                            ]),

                        Tab::make('Pengalaman Kerja')
                            ->icon(Heroicon::OutlinedBriefcase)
                            ->schema([
                                Repeater::make('experiences')
                                    ->relationship('experiences')
                                    ->label('Daftar Riwayat Pengalaman Kerja')
                                    ->addActionLabel('Tambah Pengalaman')
                                    ->schema([
                                        TextInput::make('company')
                                            ->label('Nama Perusahaan')
                                            ->placeholder('Contoh: PT Danpac Pharma')
                                            ->maxLength(255),

                                        TextInput::make('position')
                                            ->label('Jabatan / Posisi')
                                            ->placeholder('Contoh: Backend Developer')
                                            ->maxLength(255),

                                        TextInput::make('start_date')
                                            ->label('Periode Mulai')
                                            ->placeholder('Contoh: Jan 2021 / 2021-01')
                                            ->maxLength(50),

                                        TextInput::make('end_date')
                                            ->label('Periode Selesai')
                                            ->placeholder('Contoh: Des 2023 / Present')
                                            ->maxLength(50),
                                    ])
                                    ->columns(2)
                                    ->columnSpanFull()
                                    ->defaultItems(0)
                                    ->collapsible()
                                    ->itemLabel(fn (array $state): ?string => ($state['position'] ?? null) ? "{$state['position']}".(($state['company'] ?? null) ? " pada {$state['company']}" : '') : null),
                            ]),

                        Tab::make('Riwayat Pendidikan')
                            ->icon(Heroicon::OutlinedAcademicCap)
                            ->schema([
                                Repeater::make('educations')
                                    ->relationship('educations')
                                    ->label('Daftar Riwayat Pendidikan')
                                    ->addActionLabel('Tambah Pendidikan')
                                    ->schema([
                                        Select::make('degree')
                                            ->label('Jenjang Pendidikan')
                                            ->options([
                                                'SMA/SMK' => 'SMA / SMK',
                                                'D3' => 'D3 / Diploma',
                                                'D4' => 'D4',
                                                'S1' => 'S1 / Sarjana',
                                                'S2' => 'S2 / Magister',
                                                'S3' => 'S3 / Doktoral',
                                            ])
                                            ->required(),

                                        TextInput::make('major')
                                            ->label('Jurusan / Program Studi')
                                            ->placeholder('Contoh: Teknik Informatika')
                                            ->maxLength(255),

                                        TextInput::make('institution')
                                            ->label('Institusi / Nama Kampus / Sekolah')
                                            ->placeholder('Contoh: Universitas Indonesia')
                                            ->required()
                                            ->maxLength(255),
                                    ])
                                    ->columns(3)
                                    ->columnSpanFull()
                                    ->defaultItems(0)
                                    ->collapsible()
                                    ->itemLabel(fn (array $state): ?string => ($state['degree'] ?? null) ? "{$state['degree']}".(($state['institution'] ?? null) ? " - {$state['institution']}" : '') : null),
                            ]),

                        Tab::make('Keahlian & Keterampilan')
                            ->icon(Heroicon::OutlinedSparkles)
                            ->schema([
                                Repeater::make('skills')
                                    ->relationship('skills')
                                    ->label('Daftar Keahlian Kandidat')
                                    ->addActionLabel('Tambah Keahlian')
                                    ->schema([
                                        Select::make('skill_id')
                                            ->label('Keahlian (Skill)')
                                            ->relationship('skill', 'name')
                                            ->searchable()
                                            ->preload()
                                            ->createOptionForm([
                                                TextInput::make('name')
                                                    ->label('Nama Keahlian')
                                                    ->required()
                                                    ->maxLength(255),
                                            ])
                                            ->required(),

                                        TextInput::make('year_experience')
                                            ->label('Lama Pengalaman (Tahun)')
                                            ->numeric()
                                            ->default(1)
                                            ->minValue(0)
                                            ->maxValue(50)
                                            ->required(),
                                    ])
                                    ->columns(2)
                                    ->columnSpanFull()
                                    ->defaultItems(0)
                                    ->collapsible(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
