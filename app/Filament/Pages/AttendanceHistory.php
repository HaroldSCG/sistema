<?php

namespace App\Filament\Pages;

class AttendanceHistory extends BasePage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';
    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';
    protected static ?string $navigationLabel = 'Historial';
    protected static ?string $title = 'Historial de asistencia';
    protected string $view = 'filament.pages.attendance-history';
}
