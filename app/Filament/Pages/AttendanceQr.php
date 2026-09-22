<?php

namespace App\Filament\Pages;

use App\Filament\Pages\BasePage;

class AttendanceQr extends BasePage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-qr-code';
    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';
    protected static ?string $navigationLabel = 'Registro QR';
    protected static ?string $title = 'Registro de asistencia por QR';
    protected string $view = 'filament.pages.attendance-qr';
}
