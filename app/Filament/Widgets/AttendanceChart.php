<?php

namespace App\Filament\Widgets;

use App\Models\Attendance;
use Filament\Widgets\ChartWidget;

class AttendanceChart extends ChartWidget
{
    protected ?string $heading = 'Gráfico de asistencia';

    protected function getData(): array
    {
        return [
            'datasets' => [
                [
                    'label' => 'Asistencia semanal',
                    'data' => [
                        Attendance::where('status', 'Presente')->whereDate('date', now()->subDays(6))->count(),
                        Attendance::where('status', 'Presente')->whereDate('date', now()->subDays(5))->count(),
                        Attendance::where('status', 'Presente')->whereDate('date', now()->subDays(4))->count(),
                        Attendance::where('status', 'Presente')->whereDate('date', now()->subDays(3))->count(),
                        Attendance::where('status', 'Presente')->whereDate('date', now()->subDays(2))->count(),
                        Attendance::where('status', 'Presente')->whereDate('date', now()->subDay())->count(),
                        Attendance::where('status', 'Presente')->whereDate('date', now())->count(),
                    ],
                ],
            ],
            'labels' => ['-6d', '-5d', '-4d', '-3d', '-2d', 'Ayer', 'Hoy'],
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
