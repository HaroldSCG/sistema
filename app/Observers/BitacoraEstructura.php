<?php

namespace App\Observers;

use App\Enums\TipoBitacora;
use App\Models\Carrera;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Support\Bitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Catálogos de la estructura académica que se editan con Eloquent
 * (jornadas, secciones, niveles, carreras y categorías de incidencia):
 * cada alta, cambio y baja queda en Administración y docentes.
 */
class BitacoraEstructura
{
    /** Columnas que no se anotan como cambio. */
    private const IGNORAR = ['Fecha_creacion', 'Fecha_actualizacion', 'ID_carrera_key', 'Tipo_movimiento'];

    public function created(Model $modelo): void
    {
        Bitacora::registrar(TipoBitacora::Estructura, 'Se creó '.self::que($modelo).': '.self::nombre($modelo),
            self::filas($modelo->getAttributes(), $modelo), self::datos($modelo));
    }

    public function updated(Model $modelo): void
    {
        $cambiados = array_diff_key($modelo->getChanges(), array_flip(self::IGNORAR));

        if ($cambiados === []) {
            return;
        }

        $etiquetas = array_combine(array_keys($cambiados), array_map(fn ($c) => str_replace('_', ' ', $c), array_keys($cambiados)));

        Bitacora::registrar(TipoBitacora::Estructura, 'Se modificó '.self::que($modelo).': '.self::nombre($modelo), [
            'Cambios' => Bitacora::cambios($modelo->getOriginal(), $modelo->getAttributes(), $etiquetas),
        ], self::datos($modelo));
    }

    public function deleted(Model $modelo): void
    {
        Bitacora::registrar(TipoBitacora::Estructura, 'Se eliminó '.self::que($modelo).': '.self::nombre($modelo),
            self::filas($modelo->getAttributes(), $modelo), self::datos($modelo));
    }

    private static function que(Model $modelo): string
    {
        return match (true) {
            $modelo instanceof Jornada => 'la jornada',
            $modelo instanceof GradoSeccion => 'la sección',
            $modelo instanceof NivelAcademico => 'el nivel',
            $modelo instanceof Carrera => 'la carrera',
            $modelo instanceof CategoriaIncidenciaActitudinal => 'la categoría de incidencia',
            default => 'el registro',
        };
    }

    private static function nombre(Model $modelo): string
    {
        return match (true) {
            $modelo instanceof Jornada => (string) $modelo->Nombre_jornada,
            $modelo instanceof GradoSeccion => self::seccion($modelo),
            $modelo instanceof NivelAcademico => (string) $modelo->Nombre_nivel,
            $modelo instanceof Carrera => (string) $modelo->Nombre_carrera,
            $modelo instanceof CategoriaIncidenciaActitudinal => (string) $modelo->Nombre_categoria,
            default => '#'.$modelo->getKey(),
        };
    }

    private static function seccion(GradoSeccion $seccion): string
    {
        try {
            $texto = DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$seccion->getKey()])->t ?? null;
        } catch (Throwable) {
            $texto = null;
        }

        return $texto ?: "grado {$seccion->Grado}, sección {$seccion->Seccion} ({$seccion->Anio})";
    }

    /** @return array<string, mixed> */
    private static function filas(array $atributos, Model $modelo): array
    {
        $filas = [];
        foreach (array_diff_key($atributos, array_flip([...self::IGNORAR, $modelo->getKeyName()])) as $campo => $valor) {
            $filas[str_replace('_', ' ', $campo)] = $valor;
        }

        return $filas;
    }

    /** @return array<string, mixed> */
    private static function datos(Model $modelo): array
    {
        return ['tabla' => $modelo->getTable(), 'id' => $modelo->getKey()];
    }
}
