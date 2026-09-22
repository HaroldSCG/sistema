<?php

namespace App\Filament\Widgets;

use App\Models\Teacher;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TeacherStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Total de docentes', (string) Teacher::count())
                ->description('Docentes activos en el sistema')
                ->icon('heroicon-o-user-group'),
        ];
    }
}
