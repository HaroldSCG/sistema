<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Tablas protegidas y vistas: Eloquent solo lee. Toda escritura va por un
 * sp_* a través de App\Services\ProcedimientosService.
 */
trait SoloLectura
{
    public static function bootSoloLectura(): void
    {
        $bloquear = function ($modelo): never {
            throw new LogicException(sprintf(
                '%s es de solo lectura; use el procedimiento almacenado correspondiente.',
                $modelo->getTable(),
            ));
        };

        static::saving($bloquear);
        static::deleting($bloquear);
    }
}
