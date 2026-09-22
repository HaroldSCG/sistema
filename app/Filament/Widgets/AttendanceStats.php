<?php

namespace App\Filament\Widgets;

use App\Models\Attendance;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class AttendanceStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $total = Attendance::count();
        $present = Attendance::where('status', 'Presente')->count();
        $percentage = $total > 0 ? round(($present / $total) * 100, 2) : 0;

        return [
            Stat::make('Porcentaje de asistencia', $percentage . '%')
                ->description("$present de $total registros presentes")
                ->icon('heroicon-o-check-badge'),
        ];
    }
}
