<?php

namespace App\Services;

use App\Models\Estudiante;
use Illuminate\Support\Collection;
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

    /**
     * Activos sin inscripción abierta en el año ni en uno posterior: los que
     * se pueden inscribir en una sección del año. Incluye a los que siguen
     * en una sección de un año anterior (pasan de grado) y a los retirados
     * del año (reingresan). Con su última sección, de la fotografía del
     * historial.
     *
     * @return Collection<int, object{ID_estudiante: int, Codigo_personal: string, Nombre: string, Apellido: string, Ultima_seccion: ?int, Ultima_texto: ?string, Ultima_jornada: ?string}>
     */
    public function sinSeccion(int $anio): Collection
    {
        $ultima = fn (string $columna) => DB::table('Historial_estudiante as u')
            ->select("u.{$columna}")
            ->whereColumn('u.ID_estudiante', 'e.ID_estudiante')
            ->orderByDesc('u.Fecha_inicio')
            ->orderByDesc('u.ID_historial')
            ->limit(1);

        return DB::table('Estudiante as e')
            ->where('e.Estado', 1)
            ->whereNotExists(fn ($q) => $q->from('Historial_estudiante as h')
                ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
                ->whereColumn('h.ID_estudiante', 'e.ID_estudiante')
                ->whereNull('h.Fecha_fin')
                ->where('gs.Anio', '>=', $anio))
            ->select('e.ID_estudiante', 'e.Codigo_personal', 'e.Nombre', 'e.Apellido')
            ->selectSub($ultima('ID_gradoseccion'), 'Ultima_seccion')
            ->selectSub($ultima('Grado_seccion_texto'), 'Ultima_texto')
            ->selectSub($ultima('Nombre_jornada'), 'Ultima_jornada')
            ->orderBy('e.Apellido')
            ->orderBy('e.Nombre')
            ->get();
    }

    /**
     * Activos con inscripción abierta en la sección: los que se pueden
     * trasladar desde ella.
     *
     * @return Collection<int, object{ID_estudiante: int, Codigo_personal: string, Nombre: string, Apellido: string, Fecha_inicio: string}>
     */
    public function inscritosEn(int $idSeccion): Collection
    {
        return DB::table('Historial_estudiante as h')
            ->join('Estudiante as e', 'e.ID_estudiante', '=', 'h.ID_estudiante')
            ->where('h.ID_gradoseccion', $idSeccion)
            ->whereNull('h.Fecha_fin')
            ->where('e.Estado', 1)
            ->select('e.ID_estudiante', 'e.Codigo_personal', 'e.Nombre', 'e.Apellido', 'h.Fecha_inicio')
            ->orderBy('e.Apellido')
            ->orderBy('e.Nombre')
            ->get();
    }

    /**
     * Inscritos con inscripción abierta por sección del año, para elegir el
     * origen de un traslado.
     *
     * @return array<int, int> ID_gradoseccion => cantidad
     */
    public function inscritosPorSeccion(int $anio): array
    {
        return DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->join('Estudiante as e', 'e.ID_estudiante', '=', 'h.ID_estudiante')
            ->where('gs.Anio', $anio)
            ->whereNull('h.Fecha_fin')
            ->where('e.Estado', 1)
            ->groupBy('h.ID_gradoseccion')
            ->selectRaw('h.ID_gradoseccion, COUNT(*) AS n')
            ->pluck('n', 'ID_gradoseccion')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
