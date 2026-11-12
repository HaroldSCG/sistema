<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que comparten las pantallas que muestran el estado Suspendido: su ID
 * en Estado_asistencia y el color de cada estado de asistencia.
 */
final class Suspensiones
{
    /** Estado_asistencia.ID_estado de un día de suspensión. */
    public const ESTADO = 4;

    public const NOMBRE = 'Suspendido';

    /** Estados de una suspensión según v_suspension_estudiante.Estado_actual. */
    public const ESTADOS = ['Programada', 'En curso', 'Terminada', 'Anulada'];

    /** Color del badge de un estado de asistencia por su nombre. */
    public static function colorEstado(?string $estado): string
    {
        return match ($estado) {
            'Presente' => 'success',
            'Tarde' => 'warning',
            'Ausente' => 'danger',
            self::NOMBRE => 'info',
            default => 'gray',
        };
    }

    public static function colorSuspension(?string $estado): string
    {
        return match ($estado) {
            'En curso' => 'danger',
            'Programada' => 'warning',
            'Terminada' => 'success',
            default => 'gray',
        };
    }

    /** La fila trae ID_estado o Nombre_estado de una asistencia Suspendido. */
    public static function esSuspendido(Model $registro): bool
    {
        return (int) ($registro->ID_estado ?? 0) === self::ESTADO || ($registro->Nombre_estado ?? null) === self::NOMBRE;
    }
}
