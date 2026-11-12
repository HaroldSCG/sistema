<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Consultas de solo lectura del módulo Suspensiones: el bimestre en curso,
 * el bimestre de un estudiante en una fecha (para avisar los límites antes
 * de registrar), las opciones del historial y los datos que llenan el
 * apartado de suspensión en Plantillas de incidencias. Registrar y levantar
 * van por sp_registrar_suspension y sp_levantar_suspension
 * (ProcedimientosService).
 */
class SuspensionesService
{
    /**
     * Año y bimestre de hoy en el calendario de alguna jornada; si hoy cae
     * entre bimestres o fuera de ellos, el último que ya empezó.
     *
     * @return array{anio: int, unidad: int}
     */
    public function bimestreActual(): array
    {
        $hoy = now()->toDateString();

        $fila = DB::table('Periodo_jornada as pj')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
            ->whereNotNull('pj.Fecha_inicio')
            ->where('pj.Fecha_inicio', '<=', $hoy)
            ->orderByRaw('(? BETWEEN pj.Fecha_inicio AND pj.Fecha_fin) DESC', [$hoy])
            ->orderByDesc('pj.Fecha_inicio')
            ->first(['p.Anio', 'p.Unidad']);

        return $fila
            ? ['anio' => (int) $fila->Anio, 'unidad' => (int) $fila->Unidad]
            : ['anio' => (int) now()->year, 'unidad' => 1];
    }

    /** @return array<int, int> años con bimestres, del más reciente al más antiguo */
    public function anios(): array
    {
        return DB::table('Periodo_acad')->distinct()->orderByDesc('Anio')->pluck('Anio', 'Anio')
            ->mapWithKeys(fn ($a) => [(int) $a => (int) $a])->all();
    }

    /**
     * Inscripción vigente del estudiante en la fecha y el bimestre de su
     * jornada que la contiene (null si no hay). Es lo que valida
     * sp_registrar_suspension; aquí sirve para mostrar los límites.
     *
     * @return array{seccion: string, jornada: string, id_jornada: int, unidad: ?int, inicio: ?string, fin: ?string, fin_inscripcion: string}|null
     */
    public function bimestreDeEstudiante(int $idEstudiante, string $fecha): ?array
    {
        $h = DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->where('h.ID_historial', DB::raw('fn_historial_en_fecha('.(int) $idEstudiante.', '.DB::getPdo()->quote($fecha).')'))
            ->first(['h.Grado_seccion_texto', 'h.Nombre_jornada', 'gs.ID_jornada', 'gs.Anio', 'h.Fecha_fin']);

        if (! $h) {
            return null;
        }

        $b = DB::table('Periodo_jornada as pj')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
            ->where('pj.ID_jornada', $h->ID_jornada)
            ->where('pj.Fecha_inicio', '<=', $fecha)
            ->where('pj.Fecha_fin', '>=', $fecha)
            ->first(['p.Unidad', 'pj.Fecha_inicio', 'pj.Fecha_fin']);

        return [
            'seccion' => (string) $h->Grado_seccion_texto,
            'jornada' => (string) $h->Nombre_jornada,
            'id_jornada' => (int) $h->ID_jornada,
            'unidad' => $b ? (int) $b->Unidad : null,
            'inicio' => $b?->Fecha_inicio,
            'fin' => $b?->Fecha_fin,
            'fin_inscripcion' => (string) ($h->Fecha_fin ?? "{$h->Anio}-12-31"),
        ];
    }

    /** "Nombre Apellido (código)" para el selector de estudiante. */
    public function etiquetaEstudiante(int $idEstudiante): ?string
    {
        $e = DB::table('Estudiante')->where('ID_estudiante', $idEstudiante)->first(['Nombre', 'Apellido', 'Codigo_personal']);

        return $e ? "{$e->Nombre} {$e->Apellido} ({$e->Codigo_personal})" : null;
    }

    /** Días lectivos de la jornada entre dos fechas (los que quedarían Suspendido). */
    public function diasLectivos(int $idJornada, string $desde, string $hasta): int
    {
        return (int) DB::selectOne('SELECT fn_dias_lectivos_rango(?, ?, ?) AS n', [$idJornada, $desde, $hasta])->n;
    }

    /** Suspensión vigente del estudiante hoy o más adelante (la primera), o null. */
    public function vigente(int $idEstudiante): ?object
    {
        return DB::table('v_suspension_estudiante')
            ->where('ID_estudiante', $idEstudiante)
            ->where('Estado', 1)
            ->where('Fecha_fin', '>=', now()->toDateString())
            ->orderBy('Fecha_inicio')
            ->first();
    }

    /**
     * Datos de una incidencia aprobada para precargar el registro.
     *
     * @return array{id: int, id_estudiante: int, estudiante: string, categoria: string, severidad: string, fecha: string}|null
     */
    public function solicitud(int $idSolicitud): ?array
    {
        $s = DB::table('Solicitud_actitudinal as s')
            ->join('Estudiante as e', 'e.ID_estudiante', '=', 's.ID_estudiante')
            ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 's.ID_categoria')
            ->where('s.ID_solicitud', $idSolicitud)
            ->where('s.Estado_solicitud', 2)
            ->first(['s.ID_solicitud', 's.ID_estudiante', 's.Fecha_incidencia', 'e.Nombre', 'e.Apellido', 'e.Codigo_personal', 'c.Nombre_categoria', 'c.Nivel_severidad']);

        return $s ? [
            'id' => (int) $s->ID_solicitud,
            'id_estudiante' => (int) $s->ID_estudiante,
            'estudiante' => "{$s->Nombre} {$s->Apellido} ({$s->Codigo_personal})",
            'categoria' => (string) $s->Nombre_categoria,
            'severidad' => (string) $s->Nivel_severidad,
            'fecha' => (string) $s->Fecha_incidencia,
        ] : null;
    }

    /**
     * Una suspensión para el apartado de Plantillas de incidencias: fechas
     * ISO para los campos, días lectivos, regreso y comentario.
     *
     * @return array{id: int, id_estudiante: int, id_solicitud: ?int, inicio: string, fin: string, dias: int, regreso: string, motivo: string, texto: string}|null
     */
    public function datosPlantilla(int $idSuspension): ?array
    {
        $s = DB::table('v_suspension_estudiante')->where('ID_suspension', $idSuspension)->where('Estado', 1)->first();

        return $s ? $this->paraPlantilla($s) : null;
    }

    /**
     * Suspensiones vigentes (no anuladas) del estudiante, la más reciente primero.
     *
     * @return list<array<string, mixed>>
     */
    public function listaPlantilla(int $idEstudiante): array
    {
        return DB::table('v_suspension_estudiante')
            ->where('ID_estudiante', $idEstudiante)
            ->where('Estado', 1)
            ->orderByDesc('Fecha_inicio')
            ->limit(20)
            ->get()
            ->map(fn ($s) => $this->paraPlantilla($s))
            ->all();
    }

    /**
     * Días lectivos y regreso de un rango escrito a mano en Plantillas.
     *
     * @return array{dias: ?int, regreso: ?string}
     */
    public function calcular(int $idEstudiante, string $inicio, string $fin): array
    {
        $l = $this->bimestreDeEstudiante($idEstudiante, $inicio);

        if (! $l || $fin < $inicio) {
            return ['dias' => null, 'regreso' => null];
        }

        return ['dias' => $this->diasLectivos($l['id_jornada'], $inicio, $fin), 'regreso' => $this->regreso($l['id_jornada'], $fin)];
    }

    /** @return array{id: int, id_estudiante: int, id_solicitud: ?int, inicio: string, fin: string, dias: int, regreso: string, motivo: string, texto: string} */
    protected function paraPlantilla(object $s): array
    {
        $inicio = Carbon::parse($s->Fecha_inicio);
        $fin = Carbon::parse($s->Fecha_fin);

        return [
            'id' => (int) $s->ID_suspension,
            'id_estudiante' => (int) $s->ID_estudiante,
            'id_solicitud' => $s->ID_solicitud ? (int) $s->ID_solicitud : null,
            'inicio' => $inicio->toDateString(),
            'fin' => $fin->toDateString(),
            'dias' => (int) $s->Dias_lectivos,
            'regreso' => $this->regreso((int) $s->ID_jornada, $fin->toDateString()),
            'motivo' => (string) $s->Comentario,
            'texto' => $inicio->format('d/m/Y').' al '.$fin->format('d/m/Y').' ('.$s->Estado_actual.')',
        ];
    }

    /** Primer día lectivo de la jornada después de $fin (hasta 60 días); si no hay, el día siguiente. */
    public function regreso(int $idJornada, string $fin): string
    {
        $dia = Carbon::parse($fin);

        for ($i = 1; $i <= 60; $i++) {
            $candidato = $dia->copy()->addDays($i)->toDateString();
            if ((int) DB::selectOne('SELECT fn_es_dia_lectivo(?, ?) AS l', [$idJornada, $candidato])->l === 1) {
                return $candidato;
            }
        }

        return $dia->addDay()->toDateString();
    }
}
