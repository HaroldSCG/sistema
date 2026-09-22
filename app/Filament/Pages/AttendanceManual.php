<?php

namespace App\Filament\Pages;

use App\Filament\Pages\BasePage;

class AttendanceManual extends BasePage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-pencil-square';
    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';
    protected static ?string $navigationLabel = 'Registro manual';
    protected static ?string $title = 'Registro manual de asistencia';
    protected string $view = 'filament.pages.attendance-manual';
}
