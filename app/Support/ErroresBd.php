<?php

namespace App\Support;

use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\QueryException;

/**
 * Escrituras directas a catálogos (Eloquent): los triggers validan con
 * SQLSTATE 45000 y un mensaje en español, y las claves únicas rechazan
 * duplicados. Aquí esos errores se muestran como
 * notificación y se detiene la acción de Filament, igual que hace
 * ProcedimientoException con los sp_*.
 */
final class ErroresBd
{
    /**
     * @template T
     *
     * @param  Closure(): T  $escritura
     * @return T
     *
     * @throws Halt
     */
    public static function capturar(Closure $escritura): mixed
    {
        try {
            return $escritura();
        } catch (QueryException $e) {
            if (! self::esDeNegocio($e)) {
                throw $e;
            }

            Notification::make()
                ->title('No se pudo guardar')
                ->body(self::mensaje($e))
                ->danger()
                ->persistent()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    /** Error de un trigger (45000) o clave única repetida (1062). */
    public static function esDeNegocio(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '45000' || ($e->errorInfo[1] ?? null) === 1062;
    }

    public static function mensaje(QueryException $e): string
    {
        if (($e->errorInfo[1] ?? null) === 1062) {
            return 'Ya existe un registro con esos mismos datos.';
        }

        return $e->errorInfo[2] ?? $e->getMessage();
    }
}
