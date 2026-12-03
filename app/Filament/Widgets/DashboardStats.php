<?php

namespace App\Filament\Widgets;

use App\Models\Applications;
use App\Models\JobVacancies;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class DashboardStats extends BaseWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        return [
            Stat::make('Total Lowongan Aktif', JobVacancies::active()->count())
                ->description('Jumlah lowongan yang sedang dibuka')
                ->descriptionIcon('heroicon-m-briefcase')
                ->color('gray'),
            Stat::make('Total Pelamar', Applications::count())
                ->description('Keseluruhan pelamar yang masuk')
                ->descriptionIcon('heroicon-m-user-group')
                ->color('warning'),
            Stat::make('Pelamar Diproses', Applications::where('status', '!=', 'Applied')->count())
                ->description('Kandidat dalam tahap seleksi')
                ->descriptionIcon('heroicon-m-chart-bar')
                ->color('primary'),
            Stat::make('Pelamar Diterima', Applications::where('status', '=', 'Hired')->count())
                ->description('Kandidat yang diterima')
                ->descriptionIcon('heroicon-m-trophy')
                ->color('success'),
        ];
    }
}
