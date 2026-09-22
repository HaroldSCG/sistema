<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\AttendanceChart;
use App\Filament\Widgets\AttendanceStats;
use App\Filament\Widgets\CourseStats;
use App\Filament\Widgets\IncidentStats;
use App\Filament\Widgets\RecentIncidents;
use App\Filament\Widgets\RecentStudentObservations;
use App\Filament\Widgets\StudentStats;
use App\Filament\Widgets\TeacherStats;

class Dashboard extends \Filament\Pages\Dashboard
{
    protected static string|\UnitEnum|null $navigationGroup = 'Dashboard';
    protected static ?string $navigationLabel = 'Dashboard';

    public static function getWidgets(): array
    {
        return [
            StudentStats::class,
            TeacherStats::class,
            CourseStats::class,
            AttendanceStats::class,
            IncidentStats::class,
            AttendanceChart::class,
            RecentIncidents::class,
            RecentStudentObservations::class,
        ];
    }
}
