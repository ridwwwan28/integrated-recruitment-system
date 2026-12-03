<?php

namespace App\Filament\Resources\Applications\Schemas;

use App\Models\Candidates;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class ApplicationsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Data Lamaran')
                    ->schema([
                        Select::make('candidate_id')
                            ->label('Kandidat')
                            ->relationship('candidate', 'name')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required(),

                        Select::make('job_vacant_id')
                            ->label('Lowongan Pekerjaan')
                            ->relationship(
                                name: 'vacancy',
                                titleAttribute: 'title',
                                modifyQueryUsing: fn (Builder $query, ?Model $record) => $query->where(function (Builder $subQuery) use ($record) {
                                    $subQuery->where('is_active', true)
                                        ->when($record?->job_vacant_id, fn (Builder $q, int $id) => $q->orWhere('id', $id));
                                })
                            )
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
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('Ringkasan Kualifikasi Kandidat')
                    ->description('Informasi pendidikan, pengalaman kerja, dan keahlian yang diekstrak dari CV/profil kandidat.')
                    ->schema([
                        Placeholder::make('candidate_education_summary')
                            ->label('Riwayat Pendidikan')
                            ->content(function ($record, $get): HtmlString {
                                $candidateId = $record?->candidate_id ?? $get('candidate_id');
                                if (! $candidateId) {
                                    return new HtmlString('<span class="text-gray-500 italic">Pilih kandidat terlebih dahulu.</span>');
                                }

                                $candidate = Candidates::with('educations')->find($candidateId);
                                if (! $candidate || $candidate->educations->isEmpty()) {
                                    return new HtmlString('<span class="text-gray-400 italic">Belum ada riwayat pendidikan yang tercatat.</span>');
                                }

                                $items = $candidate->educations->map(function ($edu) {
                                    $major = $edu->major ? " ({$edu->major})" : '';

                                    return "<li class='py-0.5'><strong>{$edu->degree}</strong>{$major} &mdash; {$edu->institution}</li>";
                                })->implode('');

                                return new HtmlString("<ul class='list-disc list-inside space-y-1 text-sm'>{$items}</ul>");
                            }),

                        Placeholder::make('candidate_experience_summary')
                            ->label('Riwayat Pengalaman Kerja')
                            ->content(function ($record, $get): HtmlString {
                                $candidateId = $record?->candidate_id ?? $get('candidate_id');
                                if (! $candidateId) {
                                    return new HtmlString('<span class="text-gray-500 italic">Pilih kandidat terlebih dahulu.</span>');
                                }

                                $candidate = Candidates::with('experiences')->find($candidateId);
                                if (! $candidate || $candidate->experiences->isEmpty()) {
                                    return new HtmlString('<span class="text-gray-400 italic">Belum ada riwayat pengalaman kerja yang tercatat.</span>');
                                }

                                $items = $candidate->experiences->map(function ($exp) {
                                    $dates = ($exp->start_date || $exp->end_date) ? " <span class='text-xs text-gray-500'>({$exp->start_date} - {$exp->end_date})</span>" : '';
                                    $pos = $exp->position ?? 'Posisi / Role';
                                    $comp = $exp->company ? " pada <strong>{$exp->company}</strong>" : '';

                                    return "<li class='py-0.5'>{$pos}{$comp}{$dates}</li>";
                                })->implode('');

                                return new HtmlString("<ul class='list-disc list-inside space-y-1 text-sm'>{$items}</ul>");
                            }),

                        Placeholder::make('candidate_skills_summary')
                            ->label('Keahlian & Pengalaman')
                            ->content(function ($record, $get): HtmlString {
                                $candidateId = $record?->candidate_id ?? $get('candidate_id');
                                if (! $candidateId) {
                                    return new HtmlString('<span class="text-gray-500 italic">Pilih kandidat terlebih dahulu.</span>');
                                }

                                $candidate = Candidates::with('skills.skill')->find($candidateId);
                                if (! $candidate || $candidate->skills->isEmpty()) {
                                    return new HtmlString('<span class="text-gray-400 italic">Belum ada keahlian yang tercatat.</span>');
                                }

                                $badges = $candidate->skills->map(function ($cs) {
                                    $skillName = htmlspecialchars($cs->skill?->name ?? 'Skill', ENT_QUOTES, 'UTF-8');
                                    $years = $cs->year_experience;

                                    return "<span class='inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-primary-50 text-primary-700 ring-1 ring-inset ring-primary-700/10 mr-1.5 mb-1.5'>{$skillName} ({$years} thn)</span>";
                                })->implode('');

                                return new HtmlString("<div class='flex flex-wrap gap-1'>{$badges}</div>");
                            })
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->collapsible()
                    ->columnSpanFull(),
            ]);
    }
}
