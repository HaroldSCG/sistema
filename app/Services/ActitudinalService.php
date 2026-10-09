<?php

namespace App\Services;

use App\Models\CategoriaIncidenciaActitudinal;
use Illuminate\Support\Facades\DB;

/**
 * Consultas de solo lectura del control actitudinal: bimestre y punteo de
 * un estudiante en una fecha, bimestres del año y quién falta inicializar.
 * Las escrituras van por los sp_* de ProcedimientosService.
 */
class ActitudinalService
{
    /**
     * Sección, bimestre y punteo del estudiante en una fecha, con lo que
     * suman o restan sus solicitudes pendientes de ese bimestre. Sin fila en
     * Actitudinal_est el punteo es 10: la aprobación la crea con 10. Null si
     * no tenía inscripción vigente ese día.
     *
     * @return array{ID_gradoseccion: int, Seccion: string, ID_periodo: ?int, Bimestre: ?int, Punteo: float, Pendientes: int, Pendiente_neto: float}|null
     */
    public function situacion(int $idEstudiante, string $fecha): ?array
    {
        $fila = DB::selectOne(
            'SELECT h.ID_gradoseccion, fn_texto_grado_seccion(h.ID_gradoseccion) AS Seccion,
                    p.ID_periodo, p.Unidad AS Bimestre, a.Punteo_actual
               FROM Historial_estudiante h
               JOIN Grado_seccion gs     ON gs.ID_gradoseccion = h.ID_gradoseccion
               LEFT JOIN Periodo_acad p  ON p.ID_periodo = fn_periodo_de_fecha(gs.ID_jornada, ?)
               LEFT JOIN Actitudinal_est a ON a.ID_estudiante = h.ID_estudiante AND a.ID_periodo = p.ID_periodo
              WHERE h.ID_historial = fn_historial_en_fecha(?, ?)',
            [$fecha, $idEstudiante, $fecha],
        );

        if (! $fila) {
            return null;
        }

        $pendientes = $fila->ID_periodo === null ? null : DB::table('Solicitud_actitudinal as s')
            ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 's.ID_categoria')
            ->where('s.ID_estudiante', $idEstudiante)
            ->where('s.ID_periodo', $fila->ID_periodo)
            ->where('s.Estado_solicitud', 1)
            ->selectRaw("COUNT(*) AS n, COALESCE(SUM(IF(c.Tipo_movimiento = 'SUMA', s.Puntos, -s.Puntos)), 0) AS neto")
            ->first();

        return [
            'ID_gradoseccion' => (int) $fila->ID_gradoseccion,
            'Seccion' => $fila->Seccion,
            'ID_periodo' => $fila->ID_periodo === null ? null : (int) $fila->ID_periodo,
            'Bimestre' => $fila->Bimestre === null ? null : (int) $fila->Bimestre,
            'Punteo' => (float) ($fila->Punteo_actual ?? 10),
            'Pendientes' => (int) ($pendientes->n ?? 0),
            'Pendiente_neto' => (float) ($pendientes->neto ?? 0),
        ];
    }

    /** Puntos con signo: positivos si la categoría suma, negativos si resta. */
    public static function conSigno(CategoriaIncidenciaActitudinal|string $tipo, float|string $puntos): float
    {
        $tipo = $tipo instanceof CategoriaIncidenciaActitudinal ? $tipo->Tipo_movimiento : $tipo;

        return $tipo === 'SUMA' ? (float) $puntos : -(float) $puntos;
    }

    public static function formato(float $puntos, bool $signo = false): string
    {
        return ($signo && $puntos > 0 ? '+' : '').number_format($puntos, 2);
    }

    /** @return array<int, int> Años con bimestres, del más reciente al más antiguo. */
    public function anios(): array
    {
        return DB::table('Periodo_acad')->distinct()->orderByDesc('Anio')->pluck('Anio', 'Anio')->map(fn ($a) => (int) $a)->all();
    }

    /** @return array<int, string> ID_periodo => "Bimestre N" del año. */
    public function bimestres(int $anio): array
    {
        return DB::table('Periodo_acad')
            ->where('Anio', $anio)
            ->orderBy('Unidad')
            ->pluck('Unidad', 'ID_periodo')
            ->map(fn ($unidad) => "Bimestre {$unidad}")
            ->all();
    }

    /** Unidad del bimestre en curso en alguna jornada; si ninguno está en curso, 1. */
    public function bimestreActual(int $anio): int
    {
        return (int) (DB::table('Periodo_jornada as pj')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
            ->where('p.Anio', $anio)
            ->whereRaw('fn_hoy() BETWEEN pj.Fecha_inicio AND pj.Fecha_fin')
            ->min('p.Unidad') ?? 1);
    }

    public function periodo(int $anio, int $unidad): ?int
    {
        $id = DB::table('Periodo_acad')->where('Anio', $anio)->where('Unidad', $unidad)->value('ID_periodo');

        return $id === null ? null : (int) $id;
    }

    /**
     * Estudiantes que estuvieron inscritos durante el bimestre (según el
     * calendario de la jornada de su sección) y aún no tienen punteo: los
     * mismos que crearía sp_inicializar_actitudinal_periodo.
     *
     * @param  list<int>|null  $secciones  null = todas
     */
    public function sinPunteo(int $idPeriodo, ?array $secciones = null): int
    {
        return (int) DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->join('Periodo_jornada as pj', fn ($j) => $j->on('pj.ID_jornada', '=', 'gs.ID_jornada')->where('pj.ID_periodo', '=', $idPeriodo))
            ->whereNotNull('pj.Fecha_inicio')
            ->whereColumn('h.Fecha_inicio', '<=', 'pj.Fecha_fin')
            ->whereRaw('COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio)) >= pj.Fecha_inicio')
            ->when($secciones !== null, fn ($q) => $q->whereIn('h.ID_gradoseccion', $secciones ?: [0]))
            ->whereNotExists(fn ($q) => $q->from('Actitudinal_est as a')
                ->whereColumn('a.ID_estudiante', 'h.ID_estudiante')
                ->where('a.ID_periodo', $idPeriodo))
            ->distinct()
            ->count('h.ID_estudiante');
    }

    /**
     * Movimientos aplicados al estudiante en un bimestre o en todo un año.
     *
     * @return list<array<string, mixed>>
     */
    public function bitacora(int $idEstudiante, int $anio, ?int $idPeriodo = null): array
    {
        return DB::table('Bitacora_actitudinal as b')
            ->join('Actitudinal_est as a', 'a.ID_actitudinal', '=', 'b.ID_actitudinal')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'a.ID_periodo')
            ->join('Solicitud_actitudinal as s', 's.ID_solicitud', '=', 'b.ID_solicitud')
            ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 's.ID_categoria')
            ->where('a.ID_estudiante', $idEstudiante)
            ->where('p.Anio', $anio)
            ->when($idPeriodo, fn ($q) => $q->where('a.ID_periodo', $idPeriodo))
            ->orderByDesc('b.Fecha_movimiento')
            ->orderByDesc('b.ID_bitacora')
            ->select('s.Fecha_incidencia', 'p.Unidad AS Bimestre', 'c.Nombre_categoria', 'b.Punteo_anterior', 'b.Punteo_nuevo',
                'b.Comentario', 'b.Usuario_responsable')
            ->selectRaw("CONCAT(IF(b.Tipo_movimiento = 'SUMA', '+', '-'), b.Puntos) AS Movimiento")
            ->get()
            ->map(fn ($f) => (array) $f)
            ->all();
    }
}
