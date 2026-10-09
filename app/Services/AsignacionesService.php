<?php

namespace App\Services;

use App\Models\DocenteGuia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Consultas de solo lectura del tablero de asignaciones. Las escrituras van
 * por los sp_* de ProcedimientosService.
 */
class AsignacionesService
{
    /**
     * Agrega a cada sección su texto, el docente activo hoy y el próximo
     * programado, con los ID de esas asignaciones.
     */
    public static function conDocentes(Builder $query): Builder
    {
        $asignacion = fn (int $estado, string $columna) => DB::table('v_asignacion_docente as va')
            ->select("va.{$columna}")
            ->whereColumn('va.ID_gradoseccion', 'Grado_seccion.ID_gradoseccion')
            ->where('va.ID_estado_actual', $estado)
            ->orderBy('va.Fecha_inicio')
            ->limit(1);

        return $query
            ->select('Grado_seccion.*')
            ->selectRaw('fn_texto_grado_seccion(Grado_seccion.ID_gradoseccion) AS Texto')
            ->selectSub($asignacion(1, 'ID_asignacion'), 'ID_asignacion_vigente')
            ->selectSub($asignacion(1, 'ID_docente'), 'ID_docente_vigente')
            ->selectSub($asignacion(1, 'Docente'), 'Docente_vigente')
            ->selectSub($asignacion(1, 'Fecha_fin'), 'Vigente_hasta')
            ->selectSub($asignacion(3, 'ID_asignacion'), 'ID_asignacion_programada')
            ->selectSub($asignacion(3, 'Docente'), 'Docente_programado')
            ->selectSub($asignacion(3, 'Fecha_inicio'), 'Programado_desde');
    }

    /**
     * Docentes que pueden recibir asignaciones (estado 1).
     *
     * @return array<int, string>
     */
    public function docentesActivos(?int $excluir = null): array
    {
        return DocenteGuia::query()
            ->where('Estado', 1)
            ->when($excluir, fn ($q) => $q->where('ID_docente', '<>', $excluir))
            ->orderBy('Apellido')
            ->orderBy('Nombre')
            ->get()
            ->mapWithKeys(fn (DocenteGuia $d) => [$d->ID_docente => "{$d->Apellido}, {$d->Nombre} · {$d->Codigo_docente}"])
            ->all();
    }

    /**
     * Todas las asignaciones de una sección, incluso las canceladas.
     *
     * @return list<array<string, mixed>>
     */
    public function lineaDeTiempo(int $idSeccion): array
    {
        return array_map(fn ($fila) => (array) $fila, DB::select(
            'SELECT Docente, Fecha_inicio, Fecha_fin_efectiva, Estado_actual, Motivo_cambio
               FROM v_asignacion_docente WHERE ID_gradoseccion = ?
              ORDER BY Fecha_inicio, ID_asignacion',
            [$idSeccion],
        ));
    }

    public static function color(string $estado): string
    {
        return match ($estado) {
            'Activa' => 'success',
            'Programada' => 'info',
            'Cancelada' => 'danger',
            default => 'gray',
        };
    }
}
