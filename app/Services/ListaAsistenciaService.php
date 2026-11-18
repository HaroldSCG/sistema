<?php

namespace App\Services;

use App\Models\GradoSeccion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Datos de Pasar lista en forma de matriz: una fila por estudiante inscrito
 * en la sección durante el año y una columna por día lectivo de su jornada.
 * Solo lee; el registro y la corrección siguen pasando por los
 * procedimientos (sp_registrar_asistencia y sp_corregir_asistencia).
 *
 * Estado de cada celda (clave):
 *   presente, tarde, ausente, suspendido, justificado: el registro del día.
 *     Un Presente que viene de una justificación aprobada se muestra como
 *     justificado (en la base sigue siendo Presente).
 *   sin_registro: día de hoy o pasado sin registro.
 *   futuro: día que aún no llega (no se edita).
 *   fuera: el estudiante no estaba inscrito en la sección ese día.
 * Un día sin registro dentro de una suspensión vigente se muestra con el
 * estado que dejará el cierre (suspendido o justificado), sin editar.
 */
class ListaAsistenciaService
{
    /** Claves que se cuentan en los totales, en el orden de las columnas. */
    public const CLAVES = ['presente', 'tarde', 'ausente', 'suspendido', 'justificado'];

    /** Estado_asistencia.ID_estado → clave de la celda. */
    private const ESTADOS = [1 => 'presente', 2 => 'tarde', 3 => 'ausente', 4 => 'suspendido', 5 => 'justificado'];

    /**
     * Días lectivos de la jornada en el año, con su bimestre.
     *
     * @return list<array{fecha: string, bimestre: int}>
     */
    public function fechas(int $idJornada, int $anio): array
    {
        $filas = DB::select(<<<'SQL'
            WITH RECURSIVE dias (d, fin) AS (
                SELECT MIN(pj.Fecha_inicio), MAX(pj.Fecha_fin)
                  FROM Periodo_jornada pj
                  JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
                 WHERE pj.ID_jornada = ? AND p.Anio = ? AND pj.Fecha_inicio IS NOT NULL
                UNION ALL
                SELECT DATE_ADD(d, INTERVAL 1 DAY), fin FROM dias WHERE d < fin
            )
            SELECT dias.d AS Fecha, p.Unidad
              FROM dias
              JOIN Periodo_jornada pj ON pj.ID_jornada = ? AND dias.d BETWEEN pj.Fecha_inicio AND pj.Fecha_fin
              JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo AND p.Anio = ?
             WHERE dias.d IS NOT NULL AND fn_es_dia_lectivo(?, dias.d) = 1
             ORDER BY dias.d
            SQL, [$idJornada, $anio, $idJornada, $anio, $idJornada]);

        return array_map(fn ($f) => ['fecha' => (string) $f->Fecha, 'bimestre' => (int) $f->Unidad], $filas);
    }

    /**
     * Matriz de la sección. Con $bimestre (1 a 4) solo los días de ese
     * bimestre; sin él, todo el año.
     *
     * @return array{
     *     fechas: list<array{fecha: string, bimestre: int}>,
     *     filas: list<array{id: int, codigo: string, nombre: string, nota: ?string, celdas: array<string, array<string, mixed>>, totales: array<string, int|float|null>}>,
     *     hoy: string,
     * }
     */
    public function matriz(GradoSeccion $seccion, ?int $bimestre = null): array
    {
        $hoy = now()->toDateString();
        $anio = (int) $seccion->Anio;
        $fechas = $this->fechas((int) $seccion->ID_jornada, $anio);

        if ($bimestre) {
            $fechas = array_values(array_filter($fechas, fn ($f) => $f['bimestre'] === $bimestre));
        }

        if ($fechas === []) {
            return ['fechas' => [], 'filas' => [], 'hoy' => $hoy];
        }

        $desde = $fechas[0]['fecha'];
        $hasta = end($fechas)['fecha'];

        // Inscripciones en la sección que tocan el rango (un traslado deja dos tramos).
        $inscripciones = DB::table('Historial_estudiante as h')
            ->join('Estudiante as e', 'e.ID_estudiante', '=', 'h.ID_estudiante')
            ->where('h.ID_gradoseccion', $seccion->ID_gradoseccion)
            ->where('h.Fecha_inicio', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('h.Fecha_fin')->orWhere('h.Fecha_fin', '>=', $desde))
            ->orderBy('e.Apellido')->orderBy('e.Nombre')
            ->get(['h.ID_estudiante', 'h.Fecha_inicio', 'h.Fecha_fin', 'e.Codigo_personal', 'e.Nombre', 'e.Apellido', 'e.Estado']);

        if ($inscripciones->isEmpty()) {
            return ['fechas' => $fechas, 'filas' => [], 'hoy' => $hoy];
        }

        $ids = $inscripciones->pluck('ID_estudiante')->unique()->values()->all();

        $registros = DB::table('Asistencia as a')
            ->leftJoin('Justificacion_inasistencia as ji', fn ($j) => $j->on('ji.ID_asistencia', '=', 'a.ID_asistencia')->where('ji.Estado_justificacion', '=', 2))
            ->leftJoin('Justificacion_inasistencia as jp', fn ($j) => $j->on('jp.ID_asistencia', '=', 'a.ID_asistencia')->where('jp.Estado_justificacion', '=', 1))
            ->whereIn('a.ID_estudiante', $ids)
            ->whereBetween('a.Fecha', [$desde, $hasta])
            ->get(['a.ID_asistencia', 'a.ID_estudiante', 'a.Fecha', 'a.ID_estado', 'a.Hora', 'a.Metodo_registro', 'a.Observacion',
                'a.Fecha_correccion', 'ji.ID_justificacion as Justificacion_aprobada', 'jp.ID_justificacion as Justificacion_pendiente'])
            ->groupBy('ID_estudiante');

        $suspensiones = DB::table('Suspension_estudiante')
            ->whereIn('ID_estudiante', $ids)
            ->where('Estado', 1)
            ->where('Fecha_inicio', '<=', $hasta)
            ->where('Fecha_fin', '>=', $desde)
            ->get()
            ->groupBy('ID_estudiante');

        $filas = [];

        foreach ($inscripciones->groupBy('ID_estudiante') as $id => $tramos) {
            $primero = $tramos->first();
            $porFecha = collect($registros->get($id, []))->keyBy(fn ($r) => (string) $r->Fecha);
            $suyas = collect($suspensiones->get($id, []));
            $celdas = [];

            foreach ($fechas as ['fecha' => $fecha]) {
                $inscrito = $tramos->contains(fn ($t) => $t->Fecha_inicio <= $fecha && ($t->Fecha_fin === null || $t->Fecha_fin >= $fecha));
                $suspension = $suyas->first(fn ($s) => $s->Fecha_inicio <= $fecha && $s->Fecha_fin >= $fecha);
                $celdas[$fecha] = $this->celda($fecha, $hoy, $inscrito, $porFecha->get($fecha), $suspension);
            }

            $filas[] = [
                'id' => (int) $id,
                'codigo' => (string) $primero->Codigo_personal,
                'nombre' => "{$primero->Apellido}, {$primero->Nombre}",
                'nota' => (int) $primero->Estado !== 1 ? 'Inactivo' : null,
                'celdas' => $celdas,
                'totales' => $this->totales($celdas),
            ];
        }

        return ['fechas' => $fechas, 'filas' => $filas, 'hoy' => $hoy];
    }

    /** @return array<string, mixed> */
    private function celda(string $fecha, string $hoy, bool $inscrito, ?object $registro, ?object $suspension): array
    {
        $tipoSuspension = $suspension ? $this->claveSuspension($suspension) : null;

        if (! $inscrito) {
            return ['clave' => 'fuera'];
        }

        if ($registro) {
            $clave = self::ESTADOS[(int) $registro->ID_estado] ?? 'sin_registro';
            $porJustificacion = $clave === 'presente' && $registro->Justificacion_aprobada !== null;

            return [
                'clave' => $porJustificacion ? 'justificado' : $clave,
                'id' => (int) $registro->ID_asistencia,
                'hora' => $registro->Hora ? substr((string) $registro->Hora, 0, 5) : null,
                'metodo' => $registro->Metodo_registro,
                'observacion' => $registro->Observacion,
                'corregida' => $registro->Fecha_correccion !== null,
                'por_justificacion' => $porJustificacion,
                'justificacion_pendiente' => $registro->Justificacion_pendiente !== null,
                // Los días de una suspensión se manejan desde Suspensiones y permisos.
                'editable' => ! in_array($clave, ['suspendido', 'justificado'], true) && ! $porJustificacion,
            ];
        }

        if ($fecha > $hoy) {
            return ['clave' => 'futuro', 'suspension' => $tipoSuspension];
        }

        if ($tipoSuspension) {
            return ['clave' => $tipoSuspension, 'pendiente_cierre' => true, 'editable' => false];
        }

        return ['clave' => 'sin_registro', 'editable' => true];
    }

    /** Estado que deja la suspensión en sus días: suspendido o justificado. */
    private function claveSuspension(object $suspension): string
    {
        return ($suspension->Tipo ?? 'Disciplinaria') === 'Justificada' ? 'justificado' : 'suspendido';
    }

    /**
     * Conteo por estado y porcentaje de asistencia: (presentes + tardes) entre
     * los días que cuentan (presentes, tardes y ausentes). Los Suspendido y
     * Justificado no cuentan; un Presente por justificación aprobada sí, como
     * en las métricas.
     *
     * @param  array<string, array<string, mixed>>  $celdas
     * @return array<string, int|float|null>
     */
    private function totales(array $celdas): array
    {
        $totales = array_fill_keys([...self::CLAVES, 'sin_registro'], 0);
        $asistio = 0;
        $cuentan = 0;

        foreach ($celdas as $celda) {
            $clave = $celda['clave'];

            if (! isset($totales[$clave])) {
                continue;
            }

            $totales[$clave]++;

            $presente = in_array($clave, ['presente', 'tarde'], true) || ! empty($celda['por_justificacion']);

            if ($presente || $clave === 'ausente') {
                $cuentan++;
                $asistio += $presente ? 1 : 0;
            }
        }

        $totales['porcentaje'] = $cuentan > 0 ? round($asistio * 100 / $cuentan, 1) : null;

        return $totales;
    }

    /** Hora sugerida al marcar: la actual si es hoy, la de inicio de la jornada si es un día pasado. */
    public function horaSugerida(GradoSeccion $seccion, string $fecha): string
    {
        return $fecha === now()->toDateString()
            ? now()->format('H:i')
            : substr((string) $seccion->jornada?->Hora_inicio, 0, 5);
    }

    public static function fechaCorta(string $fecha): string
    {
        return Carbon::parse($fecha)->translatedFormat('D j M');
    }
}
