<?php

namespace App\Filament\Pages;

class AcademicReport extends BaseReportPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-pie';
    protected static ?string $navigationLabel = 'Reporte académico';
    protected static ?string $title = 'Reporte académico';

    public function getDescription(): string
    {
        return 'Consulta académica por estudiante, grado, sección, curso y docente.';
    }
}
