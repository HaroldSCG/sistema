<?php

namespace App\Observers;

use App\Enums\TipoBitacora;
use App\Models\Estudiante;
use App\Support\Bitacora;

/**
 * Estudiante se escribe con Eloquent (ficha y carga desde Excel): cada
 * alta, cambio de datos, activación o baja queda en la bitácora.
 * Inscripciones, traslados y retiros pasan por sp_* (BitacoraProcedimientos).
 */
class BitacoraEstudiante
{
    private const CAMPOS = ['Nombre' => 'Nombre', 'Apellido' => 'Apellido', 'Codigo_personal' => 'Código', 'Estado' => 'Estado'];

    public function created(Estudiante $estudiante): void
    {
        Bitacora::registrar(TipoBitacora::EstudianteCreado, 'Se agregó a '.self::nombre($estudiante), [
            'Nombre' => $estudiante->Nombre,
            'Apellido' => $estudiante->Apellido,
            'Código' => $estudiante->Codigo_personal,
        ], ['ID_estudiante' => $estudiante->getKey()]);
    }

    public function updated(Estudiante $estudiante): void
    {
        $cambios = array_intersect_key($estudiante->getChanges(), self::CAMPOS);

        if ($cambios === []) {
            return;
        }

        if (array_keys($cambios) === ['Estado']) {
            $activo = (int) $estudiante->Estado === 1;
            Bitacora::registrar(TipoBitacora::EstudianteEstado, ($activo ? 'Se activó a ' : 'Se desactivó a ').self::nombre($estudiante), [
                'Estudiante' => self::nombre($estudiante),
                'Estado' => ($activo ? 'Inactivo → Activo' : 'Activo → Inactivo'),
            ], ['ID_estudiante' => $estudiante->getKey()]);

            return;
        }

        Bitacora::registrar(TipoBitacora::EstudianteEditado, 'Se modificaron los datos de '.self::nombre($estudiante), [
            'Estudiante' => self::nombre($estudiante),
            'Cambios' => Bitacora::cambios(self::legible($estudiante->getOriginal()), self::legible($estudiante->getAttributes()), self::CAMPOS),
        ], ['ID_estudiante' => $estudiante->getKey()]);
    }

    public function deleted(Estudiante $estudiante): void
    {
        Bitacora::registrar(TipoBitacora::EstudianteEliminado, 'Se eliminó a '.self::nombre($estudiante), [
            'Nombre' => $estudiante->Nombre,
            'Apellido' => $estudiante->Apellido,
            'Código' => $estudiante->Codigo_personal,
        ], ['ID_estudiante' => $estudiante->getKey()]);
    }

    private static function nombre(Estudiante $estudiante): string
    {
        return "{$estudiante->Nombre} {$estudiante->Apellido} ({$estudiante->Codigo_personal})";
    }

    /** @param  array<string, mixed>  $fila */
    private static function legible(array $fila): array
    {
        if (array_key_exists('Estado', $fila)) {
            $fila['Estado'] = (int) $fila['Estado'] === 1 ? 'Activo' : 'Inactivo';
        }

        return $fila;
    }
}
