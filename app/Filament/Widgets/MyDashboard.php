<?php

namespace App\Filament\Widgets;

use App\Models\Applications;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

class MyDashboard extends BaseWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Top 5 Kandidat Berdasarkan Skor CV')
            ->query(
                Applications::query()
                    ->with(['candidate', 'vacancy'])
                    ->whereHas('vacancy', fn (Builder $query) => $query->active())
                    ->leftJoin('application_scores', 'applications.id', '=', 'application_scores.application_id')
                    ->select('applications.*', 'application_scores.percentage')
                    ->orderByDesc('application_scores.percentage')
                    ->limit(5)
            )
            ->columns([
                Tables\Columns\TextColumn::make('candidate.name')
                    ->label('Nama Kandidat')
                    ->searchable(),
                Tables\Columns\TextColumn::make('vacancy.title')
                    ->label('Lowongan'),
                Tables\Columns\TextColumn::make('percentage')
                    ->label('Skor CV')
                    ->formatStateUsing(fn ($state) => $state ? "{$state}%" : 'Belum dinilai')
                    ->badge()
                    ->color(fn ($state) => $state >= 80 ? 'success' : ($state >= 50 ? 'warning' : 'gray')),
                Tables\Columns\TextColumn::make('status')
                    ->badge(),
            ])
            ->paginated(false);
    }
}
