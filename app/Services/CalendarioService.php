<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Consultas de solo lectura del calendario académico que usan las páginas
 * de Años, Bimestres y Feriados. Las escrituras van por ProcedimientosService.
 */
class CalendarioService
{
    /** Días de la semana como los guarda Jornada_dia (WEEKDAY() + 1). */
    public const DIAS_SEMANA = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    /**
     * Por jornada, cuántos de los 4 bimestres del año tienen fechas.
     *
     * @return Collection<int, object{ID_jornada: int, Nombre_jornada: string, Configurados: int}>
     */
    public function progresoBimestres(int $anio): Collection
    {
        return DB::table('Periodo_jornada as pj')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
            ->join('Jornada as j', 'j.ID_jornada', '=', 'pj.ID_jornada')
            ->where('p.Anio', $anio)
            ->groupBy('j.ID_jornada', 'j.Nombre_jornada')
            ->orderBy('j.ID_jornada')
            ->selectRaw('j.ID_jornada, j.Nombre_jornada, CAST(SUM(pj.Fecha_inicio IS NOT NULL AND pj.Fecha_fin IS NOT NULL) AS UNSIGNED) AS Configurados')
            ->get();
    }

    /**
     * Fechas de los bimestres del año: [ID_jornada][Unidad] => [inicio, fin].
     *
     * @return array<int, array<int, array{0: ?string, 1: ?string}>>
     */
    public function fechasBimestres(int $anio): array
    {
        $fechas = [];

        DB::table('Periodo_jornada as pj')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
            ->where('p.Anio', $anio)
            ->get(['pj.ID_jornada', 'p.Unidad', 'pj.Fecha_inicio', 'pj.Fecha_fin'])
            ->each(function ($fila) use (&$fechas) {
                $fechas[(int) $fila->ID_jornada][(int) $fila->Unidad] = [$fila->Fecha_inicio, $fila->Fecha_fin];
            });

        return $fechas;
    }

    /** Asistencias ya registradas en una fecha, en una jornada o en todas. */
    public function asistenciasEnFecha(string $fecha, ?int $idJornada = null): int
    {
        return DB::table('Asistencia as a')
            ->join('Historial_estudiante as h', 'h.ID_historial', '=', 'a.ID_historial')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->where('a.Fecha', $fecha)
            ->when($idJornada, fn ($q) => $q->where('gs.ID_jornada', $idJornada))
            ->count();
    }

    /**
     * Ventana de asistencia de una jornada, igual que la calcula la base:
     * el registro abre Anticipacion_min antes del inicio, es Presente hasta
     * inicio + Tolerancia_min (incluido), Tarde hasta antes del fin, y al
     * llegar el fin se cierra el día (fn_estado_por_hora).
     *
     * @return array{abre: string, presente_hasta: string, cierre: string}|null
     */
    public function ventana(?string $horaInicio, ?string $horaFin, mixed $toleranciaMin, mixed $anticipacionMin): ?array
    {
        if (blank($horaInicio) || blank($horaFin)) {
            return null;
        }

        $inicio = Carbon::createFromFormat('H:i', substr($horaInicio, 0, 5));
        $fin = Carbon::createFromFormat('H:i', substr($horaFin, 0, 5));

        return [
            'abre' => $inicio->copy()->subMinutes((int) $anticipacionMin)->format('H:i'),
            'presente_hasta' => $inicio->copy()->addMinutes((int) $toleranciaMin)->format('H:i'),
            'cierre' => $fin->format('H:i'),
        ];
    }
}
