<?php

namespace App\Filament\Pages;

class InstitutionalReport extends BaseReportPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-library';
    protected static ?string $navigationLabel = 'Reporte institucional';
    protected static ?string $title = 'Reporte institucional';

    public function getDescription(): string
    {
        return 'Indicadores generales de la institución.';
    }
}
