<?php

namespace App\Support;

use App\Enums\TipoBitacora;
use App\Services\MantenimientoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Traduce cada sp_* que llama ProcedimientosService a filas de la bitácora,
 * con los nombres (estudiante, sección, docente, categoría) que el
 * procedimiento solo recibe como ID. Un sp_* rechazado (SQLSTATE 45000)
 * queda en Sistema. El registro de asistencia correcto no se anota: ya
 * queda en Asistencia y serían cientos de filas al día.
 * Nada de esto interrumpe la operación: un fallo aquí solo va al log.
 */
final class BitacoraProcedimientos
{
    /** Qué intentaba hacer cada procedimiento, para "No se pudo …". */
    private const ACCIONES = [
        'sp_crear_anio_academico' => 'crear el año académico',
        'sp_generar_periodos_jornada' => 'generar los periodos por jornada',
        'sp_configurar_bimestres_jornada' => 'configurar los bimestres de una jornada',
        'sp_registrar_dia_no_laborable' => 'registrar un día no laborable',
        'sp_anular_dia_no_laborable' => 'anular un día no laborable',
        'sp_asignar_docente' => 'asignar un docente',
        'sp_cambiar_docente' => 'cambiar el docente de una sección',
        'sp_quitar_docente' => 'quitar el docente de una sección',
        'sp_cancelar_asignacion_docente' => 'cancelar una asignación docente',
        'sp_inscribir_estudiante' => 'inscribir a un estudiante',
        'sp_trasladar_estudiante' => 'cambiar de sección a un estudiante',
        'sp_retirar_estudiante' => 'retirar a un estudiante',
        'sp_registrar_asistencia' => 'registrar la asistencia',
        'sp_corregir_asistencia' => 'corregir una asistencia',
        'sp_cerrar_asistencia_dia' => 'cerrar un día de asistencia',
        'sp_cerrar_asistencia_pendiente' => 'cerrar los días pendientes',
        'sp_solicitar_justificacion' => 'solicitar una justificación',
        'sp_resolver_justificacion' => 'resolver una justificación',
        'sp_inicializar_actitudinal_periodo' => 'iniciar los punteos actitudinales de un bimestre',
        'sp_solicitar_incidencia_actitudinal' => 'solicitar una incidencia actitudinal',
        'sp_resolver_incidencia_actitudinal' => 'resolver una incidencia actitudinal',
        'sp_registrar_suspension' => 'registrar una suspensión o un permiso justificado',
        'sp_levantar_suspension' => 'levantar una suspensión',
        'sp_mantenimiento' => 'ejecutar el mantenimiento',
        'sp_auditoria_consistencia' => 'ejecutar la auditoría de consistencia',
    ];

    /** Procedimientos cuyo primer parámetro es el ID del estudiante. */
    private const CON_ESTUDIANTE = [
        'sp_inscribir_estudiante', 'sp_trasladar_estudiante', 'sp_retirar_estudiante',
        'sp_registrar_asistencia', 'sp_solicitar_incidencia_actitudinal', 'sp_registrar_suspension',
    ];

    /**
     * Antes del CALL: lo que el procedimiento va a cambiar y después ya no
     * se puede leer.
     *
     * @return array<string, mixed>
     */
    public function antes(string $procedimiento, array $parametros): array
    {
        try {
            return match ($procedimiento) {
                'sp_cambiar_docente' => ['docente' => $this->docenteVigente((int) $parametros[0])],
                'sp_trasladar_estudiante', 'sp_retirar_estudiante' => ['seccion' => $this->seccionVigente((int) $parametros[0])],
                'sp_corregir_asistencia' => ['asistencia' => $this->asistencia((int) $parametros[0])],
                'sp_cerrar_asistencia_pendiente' => ['cierres' => DB::table('Cierre_asistencia')->count()],
                'sp_levantar_suspension' => ['suspension' => (array) (DB::table('v_suspension_estudiante')->where('ID_suspension', (int) $parametros[0])->first() ?? [])],
                default => [],
            };
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $filas  resultado del procedimiento
     * @param  array<string, mixed>  $antes  lo que devolvió antes()
     */
    public function exito(string $procedimiento, array $parametros, array $filas, array $antes): void
    {
        $fila = $filas[0] ?? [];
        $p = array_values($parametros);

        try {
            match ($procedimiento) {
                'sp_crear_anio_academico' => Bitacora::registrar(TipoBitacora::Calendario, "Se creó el año académico {$p[0]}", ['Año' => $p[0]], ['anio' => $p[0]]),
                'sp_generar_periodos_jornada' => Bitacora::registrar(TipoBitacora::Calendario, "Se generaron los periodos de cada jornada para {$p[0]}", ['Año' => $p[0]], ['anio' => $p[0]]),
                'sp_configurar_bimestres_jornada' => $this->bimestres($p),
                'sp_registrar_dia_no_laborable' => $this->diaNoLaborable($p),
                'sp_anular_dia_no_laborable' => $this->diaAnulado($p),
                'sp_asignar_docente' => $this->asignacion(TipoBitacora::DocenteAsignado, (int) ($fila['ID_asignacion'] ?? 0), ['Motivo' => $p[4] ?? null]),
                'sp_cambiar_docente' => $this->cambioDocente($p, $fila, $antes),
                'sp_quitar_docente' => $this->asignacion(TipoBitacora::DocenteQuitado, (int) ($fila['ID_asignacion'] ?? 0), ['Hasta' => self::fecha($p[1]), 'Motivo' => $p[2] ?? null]),
                'sp_cancelar_asignacion_docente' => $this->asignacion(TipoBitacora::AsignacionCancelada, (int) $p[0], ['Motivo' => $p[1] ?? null]),
                'sp_inscribir_estudiante' => $this->inscripcion($p, $fila),
                'sp_trasladar_estudiante' => $this->traslado($p, $fila, $antes),
                'sp_retirar_estudiante' => $this->retiro($p, $antes),
                'sp_corregir_asistencia' => $this->correccion($p, $fila, $antes),
                'sp_cerrar_asistencia_dia' => $this->cierre($p, $fila),
                'sp_cerrar_asistencia_pendiente' => $this->cierrePendiente($antes),
                'sp_solicitar_justificacion' => $this->justificacionSolicitada($p, $fila),
                'sp_resolver_justificacion' => $this->justificacionResuelta($p),
                'sp_inicializar_actitudinal_periodo' => Bitacora::registrar(TipoBitacora::Calendario,
                    'Se iniciaron los punteos actitudinales del '.$this->bimestre((int) $p[0]),
                    ['Bimestre' => $this->bimestre((int) $p[0]), 'Punteos creados' => $fila['Filas_creadas'] ?? null],
                    ['ID_periodo' => (int) $p[0]]),
                'sp_solicitar_incidencia_actitudinal' => $this->incidenciaSolicitada($p, $fila),
                'sp_resolver_incidencia_actitudinal' => $this->incidenciaResuelta($p),
                'sp_registrar_suspension' => $this->suspension((int) ($fila['ID_suspension'] ?? 0)),
                'sp_levantar_suspension' => $this->suspensionLevantada($p, $antes),
                'sp_mantenimiento' => Bitacora::registrar(TipoBitacora::Mantenimiento, 'Mantenimiento ejecutado desde la app',
                    $fila ? MantenimientoService::resumen($fila) : null),
                default => null,
            };
        } catch (Throwable $e) {
            Log::warning("Bitácora: no se pudo describir {$procedimiento}: ".$e->getMessage());
        }
    }

    /** Un sp_* que la base rechazó con su mensaje (SQLSTATE 45000). */
    public function rechazo(string $procedimiento, array $parametros, string $mensaje): void
    {
        $p = array_values($parametros);

        try {
            $estudiante = match (true) {
                in_array($procedimiento, self::CON_ESTUDIANTE, true) => $this->estudiante((int) $p[0]),
                in_array($procedimiento, ['sp_corregir_asistencia', 'sp_solicitar_justificacion'], true) => $this->asistencia((int) $p[0])['estudiante'] ?? null,
                default => null,
            };

            if ($procedimiento === 'sp_registrar_asistencia') {
                // Pasar el código dos veces no es una falla: ya tiene su registro de hoy.
                if (DB::table('Asistencia')->where('ID_estudiante', (int) $p[0])->whereRaw('Fecha = fn_hoy()')->exists()) {
                    return;
                }

                Bitacora::registrar(TipoBitacora::RegistroFallido, 'No se registró la asistencia de '.($estudiante ?? 'un estudiante').': '.$mensaje, [
                    'Estudiante' => $estudiante,
                    'Método' => $p[2] ?? null,
                    'Hora indicada' => $p[1] ?? null,
                    'Mensaje de la base' => $mensaje,
                ], ['ID_estudiante' => (int) $p[0], 'procedimiento' => $procedimiento]);

                return;
            }

            Bitacora::registrar(TipoBitacora::OperacionRechazada, 'No se pudo '.(self::ACCIONES[$procedimiento] ?? $procedimiento).': '.$mensaje, [
                'Operación' => $procedimiento,
                'Estudiante' => $estudiante,
                ...$this->contextoRechazo($procedimiento, $p),
                'Mensaje de la base' => $mensaje,
            ], ['procedimiento' => $procedimiento]);
        } catch (Throwable $e) {
            Log::warning("Bitácora: no se pudo anotar el rechazo de {$procedimiento}: ".$e->getMessage());
        }
    }

    /**
     * Sobre qué se intentó la operación rechazada, con nombres.
     *
     * @return array<string, mixed>
     */
    private function contextoRechazo(string $procedimiento, array $p): array
    {
        return match ($procedimiento) {
            'sp_asignar_docente' => ['Sección' => $this->seccion((int) $p[0]), 'Docente' => $this->docente((int) $p[1]), 'Desde' => self::fecha($p[2])],
            'sp_cambiar_docente' => ['Sección' => $this->seccion((int) $p[0]), 'Docente nuevo' => $this->docente((int) $p[1]), 'Fecha del cambio' => self::fecha($p[2])],
            'sp_quitar_docente' => ['Sección' => $this->seccion((int) $p[0]), 'Hasta' => self::fecha($p[1])],
            'sp_inscribir_estudiante', 'sp_trasladar_estudiante' => ['Sección' => $this->seccion((int) $p[1]), 'Fecha' => self::fecha($p[2])],
            'sp_retirar_estudiante' => ['Fecha de retiro' => self::fecha($p[1])],
            'sp_cerrar_asistencia_dia' => ['Jornada' => $this->jornada((int) $p[0]), 'Fecha' => self::fecha($p[1])],
            'sp_configurar_bimestres_jornada' => ['Año' => $p[0], 'Jornada' => $this->jornada((int) $p[1])],
            'sp_registrar_dia_no_laborable', 'sp_anular_dia_no_laborable' => ['Jornada' => $p[0] === null ? 'Todas' : $this->jornada((int) $p[0]), 'Fecha' => self::fecha($p[1])],
            'sp_crear_anio_academico', 'sp_generar_periodos_jornada' => ['Año' => $p[0]],
            'sp_inicializar_actitudinal_periodo' => ['Bimestre' => $this->bimestre((int) $p[0])],
            'sp_registrar_suspension' => ['Desde' => self::fecha($p[1]), 'Hasta' => self::fecha($p[2]), 'Comentario' => $p[3] ?? null],
            'sp_levantar_suspension' => ['Suspensión' => '#'.$p[0], 'Regreso' => self::fecha($p[1] ?? null), 'Motivo' => $p[2] ?? null],
            default => [],
        };
    }

    // --- Calendario ---------------------------------------------------------

    private function bimestres(array $p): void
    {
        $jornada = $this->jornada((int) $p[1]);
        $rangos = [];
        foreach ([1, 2, 3, 4] as $i => $unidad) {
            $rangos["Bimestre {$unidad}"] = self::fecha($p[2 + $i * 2] ?? null).' al '.self::fecha($p[3 + $i * 2] ?? null);
        }

        Bitacora::registrar(TipoBitacora::Calendario, "Se configuraron los bimestres {$p[0]} de la jornada {$jornada}",
            ['Año' => $p[0], 'Jornada' => $jornada] + $rangos, ['anio' => $p[0], 'ID_jornada' => (int) $p[1]]);
    }

    private function diaNoLaborable(array $p): void
    {
        $jornada = $p[0] === null ? 'todas las jornadas' : 'la jornada '.$this->jornada((int) $p[0]);
        $tipo = mb_strtolower((string) $p[2]) === 'suspension' ? 'Suspensión' : 'Feriado';

        Bitacora::registrar(TipoBitacora::Calendario, "{$tipo} el ".self::fecha($p[1])." en {$jornada}",
            ['Fecha' => self::fecha($p[1]), 'Tipo' => $tipo, 'Jornada' => $jornada, 'Motivo' => $p[3] ?? null]);
    }

    private function diaAnulado(array $p): void
    {
        $jornada = $p[0] === null ? 'todas las jornadas' : 'la jornada '.$this->jornada((int) $p[0]);

        Bitacora::registrar(TipoBitacora::Calendario, 'Se anuló el día no laborable del '.self::fecha($p[1])." en {$jornada}",
            ['Fecha' => self::fecha($p[1]), 'Jornada' => $jornada, 'Motivo de la anulación' => $p[2] ?? null]);
    }

    // --- Docentes -------------------------------------------------------------

    /** @param  array<string, mixed>  $extra */
    private function asignacion(TipoBitacora $tipo, int $id, array $extra): void
    {
        $a = DB::table('v_asignacion_docente')->where('ID_asignacion', $id)->first();
        if (! $a) {
            return;
        }

        $descripcion = match ($tipo) {
            TipoBitacora::DocenteAsignado => "{$a->Docente} quedó como docente guía de {$a->Seccion}",
            TipoBitacora::DocenteQuitado => "Se quitó a {$a->Docente} de {$a->Seccion}",
            default => "Se canceló la asignación de {$a->Docente} a {$a->Seccion}",
        };

        Bitacora::registrar($tipo, $descripcion, [
            'Docente' => $a->Docente,
            'Sección' => $a->Seccion,
            'Jornada' => $a->Nombre_jornada,
            'Desde' => self::fecha($a->Fecha_inicio),
            'Hasta' => self::fecha($a->Fecha_fin_efectiva),
            'Estado de la asignación' => $a->Estado_actual,
        ] + $extra, ['ID_asignacion' => $id, 'ID_docente' => (int) $a->ID_docente, 'ID_gradoseccion' => (int) $a->ID_gradoseccion]);
    }

    private function cambioDocente(array $p, array $fila, array $antes): void
    {
        $a = DB::table('v_asignacion_docente')->where('ID_asignacion', (int) ($fila['ID_asignacion'] ?? 0))->first();
        $seccion = $a->Seccion ?? $this->seccion((int) $p[0]);
        $anterior = $antes['docente'] ?? 'sin docente';

        Bitacora::registrar(TipoBitacora::DocenteCambiado, "Cambio de docente en {$seccion}: {$anterior} → ".($a->Docente ?? 'otro docente'), [
            'Sección' => $seccion,
            'Jornada' => $a->Nombre_jornada ?? null,
            'Docente anterior' => $anterior,
            'Docente nuevo' => $a->Docente ?? null,
            'Fecha del cambio' => self::fecha($p[2]),
            'Motivo' => $p[3] ?? null,
        ], ['ID_asignacion' => (int) ($fila['ID_asignacion'] ?? 0), 'ID_gradoseccion' => (int) $p[0], 'ID_docente' => (int) $p[1]]);
    }

    // --- Estudiantes ----------------------------------------------------------

    private function inscripcion(array $p, array $fila): void
    {
        $estudiante = $this->estudiante((int) $p[0]);
        $reingreso = ($fila['Tipo_ingreso'] ?? '') === 'REINGRESO';

        Bitacora::registrar(TipoBitacora::Inscripcion, ($reingreso ? 'Reingreso de ' : 'Se inscribió a ')."{$estudiante} en ".($fila['Grado_seccion_texto'] ?? $this->seccion((int) $p[1])), [
            'Estudiante' => $estudiante,
            'Sección' => $fila['Grado_seccion_texto'] ?? $this->seccion((int) $p[1]),
            'Jornada' => $fila['Nombre_jornada'] ?? null,
            'Desde' => self::fecha($fila['Fecha_inicio'] ?? $p[2]),
            'Tipo de ingreso' => $reingreso ? 'Reingreso' : 'Inscripción',
            'Observación' => $p[3] ?? null,
        ], ['ID_estudiante' => (int) $p[0], 'ID_gradoseccion' => (int) $p[1]]);
    }

    private function traslado(array $p, array $fila, array $antes): void
    {
        $estudiante = $this->estudiante((int) $p[0]);
        $nueva = $fila['Grado_seccion_texto'] ?? $this->seccion((int) $p[1]);
        $anterior = $antes['seccion'] ?? null;

        Bitacora::registrar(TipoBitacora::Traslado, "{$estudiante} pasó ".($anterior ? "de {$anterior} " : '')."a {$nueva}", [
            'Estudiante' => $estudiante,
            'Sección anterior' => $anterior,
            'Sección nueva' => $nueva,
            'Jornada' => $fila['Nombre_jornada'] ?? null,
            'Fecha del cambio' => self::fecha($p[2]),
            'Motivo' => $p[3] ?? null,
        ], ['ID_estudiante' => (int) $p[0], 'ID_gradoseccion' => (int) $p[1]]);
    }

    private function retiro(array $p, array $antes): void
    {
        $estudiante = $this->estudiante((int) $p[0]);
        $seccion = $antes['seccion'] ?? null;

        Bitacora::registrar(TipoBitacora::Retiro, "Se retiró a {$estudiante}".($seccion ? " de {$seccion}" : ''), [
            'Estudiante' => $estudiante,
            'Sección' => $seccion,
            'Fecha de retiro' => self::fecha($p[1]),
            'Motivo' => $p[2] ?? null,
            'Quedó inactivo' => (bool) ($p[3] ?? false),
        ], ['ID_estudiante' => (int) $p[0]]);
    }

    private function correccion(array $p, array $fila, array $antes): void
    {
        $previa = $antes['asistencia'] ?? $this->asistencia((int) $p[0]);
        $ahora = trim(($fila['Estado'] ?? '').' '.substr((string) ($fila['Hora'] ?? ''), 0, 5));

        Bitacora::registrar(TipoBitacora::AsistenciaCorregida,
            'Asistencia de '.($previa['estudiante'] ?? 'un estudiante').' del '.self::fecha($previa['fecha'] ?? null).': '.($previa['texto'] ?? '?')." → {$ahora}", [
                'Estudiante' => $previa['estudiante'] ?? null,
                'Fecha' => self::fecha($previa['fecha'] ?? null),
                'Antes' => $previa['texto'] ?? null,
                'Ahora' => $ahora,
                'Motivo' => $p[3] ?? null,
                'Observación' => $p[2] ?? null,
            ], ['ID_asistencia' => (int) $p[0], 'ID_estudiante' => $previa['id_estudiante'] ?? null]);
    }

    // --- Suspensiones ----------------------------------------------------------

    private function suspension(int $id): void
    {
        $s = DB::table('v_suspension_estudiante')->where('ID_suspension', $id)->first();
        if (! $s) {
            return;
        }

        $justificada = ($s->Tipo ?? 'Disciplinaria') === 'Justificada';

        Bitacora::registrar(TipoBitacora::Suspension,
            ($justificada ? "Se registró un permiso justificado ({$s->Motivo}) de " : 'Se suspendió a ')
            ."{$s->Nombre_completo} del ".self::fecha($s->Fecha_inicio).' al '.self::fecha($s->Fecha_fin), [
                'Tipo' => $justificada ? "Permiso justificado: {$s->Motivo}" : 'Suspensión disciplinaria',
                'Estudiante' => "{$s->Nombre_completo} ({$s->Codigo_personal})",
                'Sección' => $s->Grado_seccion_texto,
                'Jornada' => $s->Nombre_jornada,
                'Bimestre' => "Bimestre {$s->Bimestre} de {$s->Anio}",
                'Desde' => self::fecha($s->Fecha_inicio),
                'Hasta' => self::fecha($s->Fecha_fin),
                'Días lectivos' => (int) $s->Dias_lectivos,
                'Incidencia' => $s->Categoria_incidencia,
                'Comentario' => $s->Comentario,
            ], ['ID_suspension' => $id, 'ID_estudiante' => (int) $s->ID_estudiante, 'ID_solicitud' => $s->ID_solicitud]);
    }

    private function suspensionLevantada(array $p, array $antes): void
    {
        $s = DB::table('v_suspension_estudiante')->where('ID_suspension', (int) $p[0])->first();
        if (! $s) {
            return;
        }

        $anulada = (int) $s->Estado === 2;
        $antes = $antes['suspension'] ?? [];

        Bitacora::registrar(TipoBitacora::SuspensionLevantada,
            ($anulada ? 'Se anuló la suspensión de ' : 'Se levantó la suspensión de ')."{$s->Nombre_completo}"
                .($anulada ? ' del '.self::fecha($s->Fecha_inicio) : ': regresa el '.self::fecha(Carbon::parse($s->Fecha_fin)->addDay()->toDateString())), [
                    'Estudiante' => "{$s->Nombre_completo} ({$s->Codigo_personal})",
                    'Sección' => $s->Grado_seccion_texto,
                    'Suspensión registrada' => self::fecha($s->Fecha_inicio).' al '.self::fecha($s->Fecha_fin_original),
                    'Antes terminaba' => self::fecha($antes['Fecha_fin'] ?? null),
                    'Resultado' => $anulada ? 'Anulada (no había empezado)' : 'Termina el '.self::fecha($s->Fecha_fin),
                    'Motivo' => $p[2] ?? null,
                ], ['ID_suspension' => (int) $p[0], 'ID_estudiante' => (int) $s->ID_estudiante]);
    }

    // --- Asistencia y justificaciones ------------------------------------------

    private function cierre(array $p, array $fila): void
    {
        $jornada = $this->jornada((int) $p[0]);

        Bitacora::registrar(TipoBitacora::DiaCerrado, 'Se cerró el '.self::fecha($p[1])." de la jornada {$jornada}", [
            'Jornada' => $jornada,
            'Fecha' => self::fecha($p[1]),
            'Ausencias generadas' => $fila['Ausencias_generadas'] ?? null,
        ], ['ID_jornada' => (int) $p[0]]);
    }

    private function cierrePendiente(array $antes): void
    {
        $cerrados = DB::table('Cierre_asistencia')->count() - (int) ($antes['cierres'] ?? 0);

        Bitacora::registrar(TipoBitacora::Mantenimiento, 'Cierre de días pendientes ejecutado desde la app', ['Días cerrados' => (string) $cerrados]);
    }

    private function justificacionSolicitada(array $p, array $fila): void
    {
        $a = $this->asistencia((int) $p[0]);

        Bitacora::registrar(TipoBitacora::JustificacionSolicitada,
            'Se pidió justificar '.(($a['estado'] ?? '') === 'Tarde' ? 'la llegada tarde' : 'la ausencia').' de '.($a['estudiante'] ?? 'un estudiante').' del '.self::fecha($a['fecha'] ?? null), [
                'Estudiante' => $a['estudiante'] ?? null,
                'Fecha' => self::fecha($a['fecha'] ?? null),
                'Asistencia' => $a['texto'] ?? null,
                'Tipo' => $p[1] ?? null,
                'Descripción' => $p[2] ?? null,
                'Con documento' => filled($p[3] ?? null),
                'Solicitud' => isset($fila['ID_justificacion']) ? '#'.$fila['ID_justificacion'] : null,
            ], ['ID_justificacion' => $fila['ID_justificacion'] ?? null, 'ID_asistencia' => (int) $p[0], 'ID_estudiante' => $a['id_estudiante'] ?? null]);
    }

    private function justificacionResuelta(array $p): void
    {
        $j = DB::table('Justificacion_inasistencia')->where('ID_justificacion', (int) $p[0])->first();
        $a = $j ? $this->asistencia((int) $j->ID_asistencia) : [];
        $aprobada = (bool) $p[1];
        $estudiante = $a['estudiante'] ?? 'un estudiante';

        Bitacora::registrar($aprobada ? TipoBitacora::JustificacionAprobada : TipoBitacora::JustificacionRechazada,
            "Justificación de {$estudiante} del ".self::fecha($a['fecha'] ?? null).($aprobada ? ' aprobada' : ' rechazada'), [
                'Estudiante' => $estudiante,
                'Fecha' => self::fecha($a['fecha'] ?? null),
                'Tipo' => $j->Tipo_justificacion ?? null,
                'Descripción' => $j->Descripcion ?? null,
                'Solicitó' => $j->Usuario_solicitante ?? null,
                'Comentario de la resolución' => $p[2] ?? null,
            ], ['ID_justificacion' => (int) $p[0], 'ID_estudiante' => $a['id_estudiante'] ?? null]);

        if ($aprobada && $a) {
            Bitacora::registrar(TipoBitacora::AsistenciaJustificada,
                "La asistencia de {$estudiante} del ".self::fecha($a['fecha']).' quedó como '.($a['texto'] ?? 'Presente').' por una justificación aprobada', [
                    'Estudiante' => $estudiante,
                    'Fecha' => self::fecha($a['fecha']),
                    'Tipo de justificación' => $j->Tipo_justificacion ?? null,
                ], ['ID_justificacion' => (int) $p[0], 'ID_estudiante' => $a['id_estudiante'] ?? null]);
        }
    }

    // --- Control actitudinal ----------------------------------------------------

    private function incidenciaSolicitada(array $p, array $fila): void
    {
        $estudiante = $this->estudiante((int) $p[0]);
        $categoria = DB::table('Categoria_incidencia_actitudinal')->where('ID_categoria', (int) $p[1])->first();
        $puntos = self::puntos($fila['Puntos'] ?? $p[2], $categoria->Tipo_movimiento ?? 'RESTA');

        Bitacora::registrar(TipoBitacora::IncidenciaSolicitada, "Incidencia solicitada para {$estudiante}: ".($categoria->Nombre_categoria ?? 'categoría')." ({$puntos})", [
            'Estudiante' => $estudiante,
            'Sección' => $this->seccionVigente((int) $p[0]),
            'Categoría' => $categoria->Nombre_categoria ?? null,
            'Severidad' => isset($categoria->Nivel_severidad) ? ucfirst(mb_strtolower($categoria->Nivel_severidad)) : null,
            'Puntos' => $puntos,
            'Fecha de la incidencia' => self::fecha($p[3]),
            'Descripción' => $p[4] ?? null,
            'Solicitud' => isset($fila['ID_solicitud']) ? '#'.$fila['ID_solicitud'] : null,
        ], ['ID_solicitud' => $fila['ID_solicitud'] ?? null, 'ID_estudiante' => (int) $p[0], 'ID_categoria' => (int) $p[1]]);
    }

    private function incidenciaResuelta(array $p): void
    {
        $s = DB::table('Solicitud_actitudinal as s')
            ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 's.ID_categoria')
            ->where('s.ID_solicitud', (int) $p[0])
            ->first(['s.*', 'c.Nombre_categoria', 'c.Nivel_severidad', 'c.Tipo_movimiento']);

        if (! $s) {
            return;
        }

        $aprobada = (bool) $p[1];
        $estudiante = $this->estudiante((int) $s->ID_estudiante);
        $puntos = self::puntos($s->Puntos, $s->Tipo_movimiento);

        Bitacora::registrar($aprobada ? TipoBitacora::IncidenciaAprobada : TipoBitacora::IncidenciaRechazada,
            "Incidencia de {$estudiante} ".($aprobada ? 'aprobada' : 'rechazada').": {$s->Nombre_categoria} ({$puntos})", [
                'Estudiante' => $estudiante,
                'Categoría' => $s->Nombre_categoria,
                'Puntos' => $puntos,
                'Fecha de la incidencia' => self::fecha($s->Fecha_incidencia),
                'Descripción' => $s->Descripcion,
                'Solicitó' => $s->Usuario_solicitante,
                'Fecha de la solicitud' => self::fechaHora($s->Fecha_solicitud),
                'Comentario de la resolución' => $p[2] ?? null,
                'Solicitud' => '#'.$s->ID_solicitud,
            ], ['ID_solicitud' => (int) $s->ID_solicitud, 'ID_estudiante' => (int) $s->ID_estudiante]);

        if (! $aprobada) {
            return;
        }

        $m = DB::table('Bitacora_actitudinal')->where('ID_solicitud', (int) $s->ID_solicitud)->orderByDesc('ID_bitacora')->first();
        if (! $m) {
            return;
        }

        $anterior = number_format((float) $m->Punteo_anterior, 2);
        $nuevo = number_format((float) $m->Punteo_nuevo, 2);

        Bitacora::registrar(TipoBitacora::Actitudinal, "Punteo actitudinal de {$estudiante}: {$anterior} → {$nuevo} ({$puntos})", [
            'Estudiante' => $estudiante,
            'Bimestre' => $this->bimestre((int) $s->ID_periodo),
            'Punteo anterior' => $anterior,
            'Punteo nuevo' => $nuevo,
            'Movimiento' => $puntos,
            'Por la incidencia' => "{$s->Nombre_categoria}: {$s->Descripcion}",
            'Solicitó' => $s->Usuario_solicitante,
            'Solicitud' => '#'.$s->ID_solicitud,
        ], ['ID_solicitud' => (int) $s->ID_solicitud, 'ID_estudiante' => (int) $s->ID_estudiante, 'ID_periodo' => (int) $s->ID_periodo]);
    }

    // --- Nombres -----------------------------------------------------------------

    private function estudiante(int $id): string
    {
        $e = DB::table('Estudiante')->where('ID_estudiante', $id)->first(['Nombre', 'Apellido', 'Codigo_personal']);

        return $e ? "{$e->Nombre} {$e->Apellido} ({$e->Codigo_personal})" : "estudiante #{$id}";
    }

    private function docente(int $id): string
    {
        $d = DB::table('Docente_guia')->where('ID_docente', $id)->first(['Nombre', 'Apellido', 'Codigo_docente']);

        return $d ? "{$d->Nombre} {$d->Apellido} ({$d->Codigo_docente})" : "docente #{$id}";
    }

    private function seccion(int $id): string
    {
        return (string) (DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$id])->t ?? "sección #{$id}");
    }

    private function jornada(int $id): string
    {
        return (string) (DB::table('Jornada')->where('ID_jornada', $id)->value('Nombre_jornada') ?? "#{$id}");
    }

    private function bimestre(int $idPeriodo): string
    {
        $p = DB::table('Periodo_acad')->where('ID_periodo', $idPeriodo)->first(['Anio', 'Unidad']);

        return $p ? "bimestre {$p->Unidad} de {$p->Anio}" : "periodo #{$idPeriodo}";
    }

    /** Sección vigente del estudiante (su historial abierto), con la jornada. */
    private function seccionVigente(int $idEstudiante): ?string
    {
        $h = DB::table('Historial_estudiante')->where('ID_estudiante', $idEstudiante)->whereNull('Fecha_fin')->first(['Grado_seccion_texto', 'Nombre_jornada']);

        return $h ? "{$h->Grado_seccion_texto} ({$h->Nombre_jornada})" : null;
    }

    private function docenteVigente(int $idSeccion): ?string
    {
        return DB::table('v_asignacion_docente')->where('ID_gradoseccion', $idSeccion)->where('ID_estado_actual', 1)->value('Docente');
    }

    /** @return array{estudiante: string, id_estudiante: int, fecha: string, estado: string, texto: string}|array{} */
    private function asistencia(int $id): array
    {
        $a = DB::table('Asistencia as a')
            ->join('Estado_asistencia as ea', 'ea.ID_estado', '=', 'a.ID_estado')
            ->where('a.ID_asistencia', $id)
            ->first(['a.ID_estudiante', 'a.Fecha', 'a.Hora', 'ea.Nombre_estado']);

        if (! $a) {
            return [];
        }

        return [
            'estudiante' => $this->estudiante((int) $a->ID_estudiante),
            'id_estudiante' => (int) $a->ID_estudiante,
            'fecha' => (string) $a->Fecha,
            'estado' => (string) $a->Nombre_estado,
            'texto' => trim($a->Nombre_estado.' '.substr((string) $a->Hora, 0, 5)),
        ];
    }

    private static function fecha(mixed $valor): ?string
    {
        return blank($valor) ? null : Carbon::parse((string) $valor)->format('d/m/Y');
    }

    private static function fechaHora(mixed $valor): ?string
    {
        return blank($valor) ? null : Carbon::parse((string) $valor)->format('d/m/Y H:i');
    }

    /** −2.00 para lo que resta, +1.00 para un reconocimiento. */
    private static function puntos(mixed $puntos, ?string $movimiento): string
    {
        return ($movimiento === 'SUMA' ? '+' : '−').number_format(abs((float) $puntos), 2);
    }
}
