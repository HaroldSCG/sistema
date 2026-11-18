<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que comparten las pantallas que muestran los estados Suspendido y
 * Justificado: sus ID en Estado_asistencia y el color de cada estado de
 * asistencia (verde Presente, amarillo Tarde, rojo Ausente, morado
 * Suspendido, azul Justificado).
 */
final class Suspensiones
{
    /** Estado_asistencia.ID_estado de un día de suspensión. */
    public const ESTADO = 4;

    public const NOMBRE = 'Suspendido';

    /** Estado_asistencia.ID_estado de un día de permiso justificado. */
    public const ESTADO_JUSTIFICADO = 5;

    public const NOMBRE_JUSTIFICADO = 'Justificado';

    /** Estados de una suspensión según v_suspension_estudiante.Estado_actual. */
    public const ESTADOS = ['Programada', 'En curso', 'Terminada', 'Anulada'];

    /** Color del badge de un estado de asistencia por su nombre. */
    public static function colorEstado(?string $estado): string
    {
        return match ($estado) {
            'Presente' => 'success',
            'Tarde' => 'warning',
            'Ausente' => 'danger',
            self::NOMBRE => 'suspendido',
            self::NOMBRE_JUSTIFICADO => 'info',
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

    /** Día de una suspensión de cualquier tipo (Suspendido o Justificado): no se corrige. */
    public static function esDiaDeSuspension(Model $registro): bool
    {
        return self::esSuspendido($registro)
            || (int) ($registro->ID_estado ?? 0) === self::ESTADO_JUSTIFICADO || ($registro->Nombre_estado ?? null) === self::NOMBRE_JUSTIFICADO;
    }
}
