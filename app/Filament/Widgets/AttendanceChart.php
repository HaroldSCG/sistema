<?php

namespace App\Filament\Widgets;

use App\Models\Attendance;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

class AttendanceChart extends ChartWidget
{
    protected ?string $heading = 'Gráfico de asistencia';

    protected function getData(): array
    {
        $today = now();
        $startDate = $today->copy()->subDays(6)->startOfDay();
        $rawData = Attendance::query()
            ->selectRaw('DATE(date) as attendance_date, count(*) as total')
            ->where('status', 'Presente')
            ->whereDate('date', '>=', $startDate->toDateString())
            ->groupBy('attendance_date')
            ->pluck('total', 'attendance_date');

        $labels = [];
        $dataset = [];

        for ($i = 6; $i >= 0; $i--) {
            $date = $today->copy()->subDays($i)->toDateString();
            $labels[] = Carbon::parse($date)->translatedFormat('d/m');
            $dataset[] = (int) ($rawData[$date] ?? 0);
        }

        return [
            'datasets' => [
                [
                    'label' => 'Asistencia semanal',
                    'data' => $dataset,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
