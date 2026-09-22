<?php

namespace App\Filament\Pages;

class AttendanceReport extends BaseReportPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationLabel = 'Reporte de asistencia';
    protected static ?string $title = 'Reporte de asistencia';

    public function getDescription(): string
    {
        return 'Resumen de asistencia con indicadores por estado.';
    }
}
