<?php

namespace App\Filament\Widgets;

use App\Models\Applications;
use Filament\Widgets\ChartWidget;

class DashboardChart extends ChartWidget
{
    protected ?string $heading = 'Distribusi Status Pelamar';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '300px';

    protected function getData(): array
    {
        $statuses = Applications::selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        // Fallback if there is no data
        if (empty($statuses)) {
            $statuses = ['Belum ada pelamar' => 0];
        }

        return [
            'datasets' => [
                [
                    'label' => 'Jumlah Pelamar',
                    'data' => array_values($statuses),
                    'backgroundColor' => ['#3b82f6',  '#f59e0b', '#10b981', '#8b5cf6', '#ef4444'],
                ],
            ],
            'labels' => array_keys($statuses),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
