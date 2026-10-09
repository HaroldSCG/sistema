<?php

namespace App\Services;

use App\Models\Estudiante;
use Illuminate\Support\Facades\DB;

/** Consultas de solo lectura sobre la matrícula de un estudiante. */
class MatriculaService
{
    /** Inscripción vigente hoy (v_historial_estudiante.Vigente = 1). */
    public function vigente(Estudiante $estudiante): ?object
    {
        return DB::table('v_historial_estudiante')
            ->where('ID_estudiante', $estudiante->ID_estudiante)
            ->where('Vigente', 1)
            ->orderByDesc('Fecha_inicio')
            ->first();
    }

    /**
     * Inscripción abierta (sin fecha de fin) de este año o posterior: la
     * misma condición con la que el trigger impide desactivar.
     */
    public function abierta(Estudiante $estudiante): ?object
    {
        return DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->where('h.ID_estudiante', $estudiante->ID_estudiante)
            ->whereNull('h.Fecha_fin')
            ->where('gs.Anio', '>=', DB::raw('YEAR(fn_hoy())'))
            ->select('h.*', 'gs.Anio')
            ->first();
    }

    /** % de asistencia del año con días cerrados y sin feriado. */
    public function porcentajeAsistencia(Estudiante $estudiante, int $anio): ?float
    {
        $fila = DB::table('v_metricas_asistencia_estudiante')
            ->where('ID_estudiante', $estudiante->ID_estudiante)
            ->where('Anio', $anio)
            ->selectRaw('SUM(Dias_obligatorios) AS dias, SUM(Presentes + Tardes) AS asistidos')
            ->first();

        return $fila && $fila->dias > 0 ? round(100 * $fila->asistidos / $fila->dias, 2) : null;
    }

    /** Punteo actitudinal del bimestre en curso de su jornada. */
    public function punteoActual(Estudiante $estudiante, int $idJornada): ?string
    {
        return DB::table('Actitudinal_est')
            ->where('ID_estudiante', $estudiante->ID_estudiante)
            ->where('ID_periodo', DB::raw('fn_periodo_de_fecha('.(int) $idJornada.', fn_hoy())'))
            ->value('Punteo_actual');
    }
}
