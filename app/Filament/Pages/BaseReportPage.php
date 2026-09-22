<?php

namespace App\Filament\Pages;

use App\Enums\SystemRole;

abstract class BaseReportPage extends BasePage
{
    protected static string|\UnitEnum|null $navigationGroup = 'Reportes';
    protected string $view = 'filament.pages.report-page';

    public function getDescription(): string
    {
        return 'Página base de reporte con filtros y visualización preliminar.';
    }

    protected static function allowedRoles(): array
    {
        return match (static::class) {
            InstitutionalReport::class, AdministrativeReport::class => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
                SystemRole::PersonalAdmin->value,
            ],
            default => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
                SystemRole::PersonalAdmin->value,
                SystemRole::Docente->value,
            ],
        };
    }
}
