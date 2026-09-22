<?php

namespace App\Filament\Widgets;

use App\Models\Course;
use App\Models\Section;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class CourseStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Total de cursos', (string) Course::count())
                ->icon('heroicon-o-book-open'),
            Stat::make('Total de secciones', (string) Section::count())
                ->icon('heroicon-o-squares-2x2'),
        ];
    }
}
