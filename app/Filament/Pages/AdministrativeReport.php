<?php

namespace App\Filament\Pages;

class AdministrativeReport extends BaseReportPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document';
    protected static ?string $navigationLabel = 'Reporte administrativo';
    protected static ?string $title = 'Reporte administrativo';

    public function getDescription(): string
    {
        return 'Información administrativa y estadísticas generales.';
    }
}
