<?php

namespace App\Services;

use App\Models\Jornada;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Consultas de solo lectura de la operación diaria: estado del día por
 * jornada, conteos del panel y días lectivos sin cierre. Las escrituras van
 * por los sp_* de ProcedimientosService.
 */
class AsistenciaService
{
    /**
     * Estado del día para una jornada: no lectivo (con su motivo), sin
     * empezar, en registro, terminada (sin cierre) o cerrada.
     *
     * @return array{clave: string, texto: string, motivo: ?string}
     */
    public function estadoDia(Jornada $jornada, string $fecha): array
    {
        $motivo = DB::selectOne('SELECT fn_motivo_dia_no_lectivo(?, ?) AS m', [$jornada->ID_jornada, $fecha])->m;

        if ($motivo !== null) {
            return ['clave' => 'no_lectivo', 'texto' => 'No lectivo', 'motivo' => $motivo];
        }

        if (DB::table('Cierre_asistencia')->where('ID_jornada', $jornada->ID_jornada)->where('Fecha', $fecha)->exists()) {
            return ['clave' => 'cerrado', 'texto' => 'Cerrado', 'motivo' => null];
        }

        $ahora = now();
        $dia = Carbon::parse($fecha);
        $inicio = $dia->copy()->setTimeFromTimeString($jornada->Hora_inicio)->subMinutes((int) $jornada->Anticipacion_min);
        $fin = $dia->copy()->setTimeFromTimeString($jornada->Hora_fin);

        return match (true) {
            $ahora->lt($inicio) => ['clave' => 'sin_empezar', 'texto' => 'Aún no abre', 'motivo' => null],
            $ahora->lt($fin) => ['clave' => 'en_registro', 'texto' => 'En registro', 'motivo' => null],
            default => ['clave' => 'terminada', 'texto' => 'Terminada, sin cierre', 'motivo' => null],
        };
    }

    /**
     * Conteos del día por jornada: inscritos vigentes (activos) y sus
     * registros. Los suspendidos o con permiso justificado ese día se cuentan
     * aparte (con o sin su registro Suspendido o Justificado) y no quedan en
     * "sin registro". Con $secciones,
     * solo esas secciones (alcance de docente).
     *
     * @param  list<int>|null  $secciones
     * @return array<int, array{inscritos: int, presentes: int, tardes: int, ausentes: int, suspendidos: int, sin_registro: int}>
     */
    public function conteosPorJornada(string $fecha, ?array $secciones = null): array
    {
        $filas = DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->join('Estudiante as e', 'e.ID_estudiante', '=', 'h.ID_estudiante')
            ->leftJoin('Asistencia as a', fn ($j) => $j->on('a.ID_estudiante', '=', 'h.ID_estudiante')->where('a.Fecha', '=', $fecha))
            ->leftJoin('Suspension_estudiante as su', fn ($j) => $j->on('su.ID_estudiante', '=', 'h.ID_estudiante')
                ->where('su.Estado', '=', 1)->where('su.Fecha_inicio', '<=', $fecha)->where('su.Fecha_fin', '>=', $fecha))
            ->where('gs.Anio', Carbon::parse($fecha)->year)
            ->where('h.Fecha_inicio', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('h.Fecha_fin')->orWhere('h.Fecha_fin', '>=', $fecha))
            ->where('e.Estado', 1)
            ->when($secciones !== null, fn ($q) => $q->whereIn('gs.ID_gradoseccion', $secciones ?: [0]))
            ->groupBy('gs.ID_jornada')
            ->selectRaw('gs.ID_jornada, COUNT(*) AS inscritos,
                         SUM(a.ID_estado = 1) AS presentes, SUM(a.ID_estado = 2) AS tardes,
                         SUM(a.ID_estado = 3) AS ausentes,
                         SUM(a.ID_estado IN (4, 5) OR (a.ID_asistencia IS NULL AND su.ID_suspension IS NOT NULL)) AS suspendidos,
                         SUM(a.ID_asistencia IS NULL AND su.ID_suspension IS NULL) AS sin_registro')
            ->get();

        return $filas->mapWithKeys(fn ($f) => [(int) $f->ID_jornada => [
            'inscritos' => (int) $f->inscritos,
            'presentes' => (int) $f->presentes,
            'tardes' => (int) $f->tardes,
            'ausentes' => (int) $f->ausentes,
            'suspendidos' => (int) $f->suspendidos,
            'sin_registro' => (int) $f->sin_registro,
        ]])->all();
    }

    /**
     * Secciones con inscritos y ningún registro en el día, dentro de las
     * jornadas que sí tienen registros ese día (la captura ya empezó).
     *
     * @param  list<int>|null  $secciones
     * @return list<array{ID_gradoseccion: int, Seccion: string, Nombre_jornada: string, Inscritos: int}>
     */
    public function seccionesSinCaptura(string $fecha, ?array $secciones = null): array
    {
        $alcance = $secciones === null ? '' : ' AND gs.ID_gradoseccion IN ('.implode(',', array_map('intval', $secciones ?: [0])).')';

        return array_map(fn ($f) => (array) $f, DB::select(
            "SELECT gs.ID_gradoseccion, fn_texto_grado_seccion(gs.ID_gradoseccion) AS Seccion, j.Nombre_jornada,
                    COUNT(*) AS Inscritos
               FROM Historial_estudiante h
               JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
               JOIN Jornada j        ON j.ID_jornada = gs.ID_jornada
               JOIN Estudiante e     ON e.ID_estudiante = h.ID_estudiante AND e.Estado = 1
              WHERE gs.Anio = YEAR(?)
                AND h.Fecha_inicio <= ? AND (h.Fecha_fin IS NULL OR h.Fecha_fin >= ?)
                {$alcance}
                AND EXISTS (SELECT 1 FROM Asistencia a
                              JOIN Historial_estudiante h2 ON h2.ID_historial = a.ID_historial
                              JOIN Grado_seccion g2 ON g2.ID_gradoseccion = h2.ID_gradoseccion
                             WHERE a.Fecha = ? AND g2.ID_jornada = gs.ID_jornada AND a.Metodo_registro <> 'Sistema')
              GROUP BY gs.ID_gradoseccion, j.Nombre_jornada
             HAVING SUM(EXISTS (SELECT 1 FROM Asistencia a3
                                 WHERE a3.ID_historial = h.ID_historial AND a3.Fecha = ?
                                   AND a3.Metodo_registro <> 'Sistema')) = 0
              ORDER BY j.Nombre_jornada, Seccion",
            [$fecha, $fecha, $fecha, $fecha, $fecha],
        ));
    }

    /**
     * Días lectivos del año que ya terminaron y no tienen cierre, por
     * jornada. Incluye huecos anteriores al último cierre, que el cierre
     * automático ya no revisa.
     *
     * @return list<array{ID_jornada: int, Nombre_jornada: string, Fecha: string}>
     */
    public function diasSinCierre(?int $anio = null): array
    {
        $anio ??= (int) now()->year;
        $rango = DB::table('Periodo_jornada as pj')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
            ->where('p.Anio', $anio)
            ->selectRaw('MIN(pj.Fecha_inicio) AS desde, LEAST(MAX(pj.Fecha_fin), fn_hoy()) AS hasta')
            ->first();

        if (! $rango?->desde || $rango->hasta < $rango->desde) {
            return [];
        }

        return array_map(fn ($f) => (array) $f, DB::select(
            'WITH RECURSIVE dias (d) AS (
                 SELECT CAST(? AS DATE)
                 UNION ALL SELECT d + INTERVAL 1 DAY FROM dias WHERE d < ?
             )
             SELECT j.ID_jornada, j.Nombre_jornada, d AS Fecha
               FROM dias CROSS JOIN Jornada j
              WHERE fn_es_dia_lectivo(j.ID_jornada, d) = 1
                AND (d < fn_hoy() OR TIME(fn_ahora()) >= j.Hora_fin)
                AND NOT EXISTS (SELECT 1 FROM Cierre_asistencia c WHERE c.ID_jornada = j.ID_jornada AND c.Fecha = d)
              ORDER BY d, j.ID_jornada',
            [$rango->desde, $rango->hasta],
        ));
    }
}
