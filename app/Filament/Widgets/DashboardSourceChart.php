<?php

namespace App\Filament\Widgets;

use App\Models\Applications;
use Filament\Widgets\ChartWidget;

class DashboardSourceChart extends ChartWidget
{
    protected ?string $heading = 'Sumber Pelamar';

    protected static ?int $sort = 4;

    protected function getData(): array
    {
        $sources = Applications::selectRaw('COALESCE(source, "Internal") as source_label, count(*) as count')
            ->groupBy('source_label')
            ->pluck('count', 'source_label')
            ->toArray();

        if (empty($sources)) {
            $sources = ['Belum ada data' => 0];
        }

        return [
            'datasets' => [
                [
                    'label' => 'Jumlah Pelamar',
                    'data' => array_values($sources),
                    'backgroundColor' => ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#6366f1', '#ec4899'],
                ],
            ],
            'labels' => array_keys($sources),
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }
}
