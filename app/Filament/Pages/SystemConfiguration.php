<?php

namespace App\Filament\Pages;

use App\Filament\Pages\BasePage;

class SystemConfiguration extends BasePage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static string|\UnitEnum|null $navigationGroup = 'Administración';
    protected static ?string $navigationLabel = 'Configuración';
    protected static ?string $title = 'Configuración general del sistema';
    protected string $view = 'filament.pages.system-configuration';
}
