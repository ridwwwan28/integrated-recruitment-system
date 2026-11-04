<?php

namespace App\Filament\Resources\Applications\Pages;

use App\Filament\Resources\Applications\ApplicationsResource;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;

class ViewApplications extends ViewRecord
{
    protected static string $resource = ApplicationsResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Lamaran')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('candidate.name')
                            ->label('Nama Kandidat'),
                        TextEntry::make('candidate.email')
                            ->label('Email'),
                        TextEntry::make('candidate.phone')
                            ->label('Telepon'),
                        TextEntry::make('vacancy.title')
                            ->label('Lowongan')
                            ->placeholder('Tidak Sesuai (0)'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->color(fn (string $state): string => match ($state) {
                                'applied' => 'info',
                                'screened' => 'primary',
                                'interview' => 'warning',
                                'hired' => 'success',
                                'rejected' => 'danger',
                                default => 'gray',
                            }),
                        TextEntry::make('source')
                            ->label('Sumber')
                            ->badge()
                            ->color('gray'),
                        TextEntry::make('created_at')
                            ->label('Tanggal Melamar')
                            ->dateTime('d M Y, H:i'),
                        TextEntry::make('cv_file')
                            ->label('Berkas CV')
                            ->state(function ($record) {
                                $cvDoc = $record->candidate?->documents?->whereIn('type', ['cv', 'CV'])->first();

                                return $cvDoc ? ($cvDoc->filename ?? 'Unduh CV') : 'Belum ada CV';
                            })
                            ->url(function ($record) {
                                $cvDoc = $record->candidate?->documents?->whereIn('type', ['cv', 'CV'])->first();

                                return ($cvDoc && $cvDoc->file_path) ? asset('storage/'.$cvDoc->file_path) : null;
                            }, shouldOpenInNewTab: true)
                            ->color(fn ($state) => $state !== 'Belum ada CV' ? 'primary' : 'gray')
                            ->icon(Heroicon::OutlinedDocumentArrowDown),
                    ]),

                Section::make('Ringkasan Skor CV')
                    ->description('Transparansi penilaian: berikut rincian skor per kriteria lowongan.')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('score.percentage')
                            ->label('Skor Keseluruhan')
                            ->formatStateUsing(fn ($state) => $state !== null ? "{$state}%" : 'Belum dinilai')
                            ->size(TextSize::Large)
                            ->weight(FontWeight::Bold)
                            ->color(fn ($state): string => match (true) {
                                $state >= 80 => 'success',
                                $state >= 60 => 'warning',
                                $state > 0 => 'danger',
                                default => 'gray',
                            }),
                        TextEntry::make('score.total_scores')
                            ->label('Poin Diraih')
                            ->formatStateUsing(function ($state, $record) {
                                $max = $record->score?->max_scores ?? 0;

                                return "{$state} / {$max}";
                            }),
                    ]),

                Section::make('Rincian Penilaian Per Kriteria')
                    ->description('Setiap baris menunjukkan kriteria lowongan, berapa poin yang kandidat raih, dan berapa poin maksimalnya.')
                    ->schema([
                        ViewEntry::make('score_details')
                            ->view('filament.infolists.score-details')
                            ->viewData([]),
                    ]),

                Section::make('Profil Kandidat')
                    ->collapsible()
                    ->columns(2)
                    ->schema([
                        ViewEntry::make('candidate_education')
                            ->label('Riwayat Pendidikan')
                            ->view('filament.infolists.candidate-education')
                            ->viewData([]),
                        ViewEntry::make('candidate_experience')
                            ->label('Pengalaman Kerja')
                            ->view('filament.infolists.candidate-experience')
                            ->viewData([]),
                        ViewEntry::make('candidate_skills')
                            ->label('Keahlian')
                            ->view('filament.infolists.candidate-skills')
                            ->viewData([])
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
