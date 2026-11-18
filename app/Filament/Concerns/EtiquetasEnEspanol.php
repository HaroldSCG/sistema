<?php

namespace App\Filament\Concerns;

use Illuminate\Support\Str;

/**
 * Títulos y migas en mayúscula inicial, como se escribe en español
 * ("Años académicos", no "Años Académicos").
 */
trait EtiquetasEnEspanol
{
    /** Los da el Resource de Filament que usa el trait (HasLabels). */
    abstract public static function getModelLabel(): string;

    abstract public static function getPluralModelLabel(): string;

    public static function getTitleCaseModelLabel(): string
    {
        return Str::ucfirst(static::getModelLabel());
    }

    public static function getTitleCasePluralModelLabel(): string
    {
        return Str::ucfirst(static::getPluralModelLabel());
    }
}
