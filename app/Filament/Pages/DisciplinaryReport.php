<?php

namespace App\Filament\Pages;

class DisciplinaryReport extends BaseReportPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-exclamation';
    protected static ?string $navigationLabel = 'Reporte disciplinario';
    protected static ?string $title = 'Reporte disciplinario';

    public function getDescription(): string
    {
        return 'Listado disciplinario con gravedad, estado y fecha.';
    }
}
