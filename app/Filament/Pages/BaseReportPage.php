<?php

namespace App\Filament\Pages;

use App\Filament\Pages\BasePage;

abstract class BaseReportPage extends BasePage
{
    protected static string|\UnitEnum|null $navigationGroup = 'Reportes';
    protected string $view = 'filament.pages.report-page';

    public function getDescription(): string
    {
        return 'Página base de reporte con filtros y visualización preliminar.';
    }
}
