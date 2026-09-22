<?php

namespace App\Filament\Widgets;

use App\Models\Student;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StudentStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Total de estudiantes', (string) Student::count())
                ->description('Registro general de estudiantes')
                ->icon('heroicon-o-academic-cap'),
        ];
    }
}
