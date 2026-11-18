<?php

namespace App\Services;

use App\Exceptions\ProcedimientoException;
use App\Models\User;
use App\Support\BitacoraProcedimientos;
use App\Support\TiempoReal;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PDOException;

/**
 * Capa única hacia los procedimientos sp_* de asistencia_qr: un método por
 * procedimiento. Reglas del plan:
 *  - Nunca dentro de DB::transaction(): cada sp_* abre su propia transacción.
 *  - Los p_usuario se llenan con el correo del usuario autenticado.
 *  - SQLSTATE 45000 se convierte en ProcedimientoException con el mensaje
 *    original, que la interfaz muestra como notificación.
 *  - Cada escritura avisa al panel diario en tiempo real (TiempoReal).
 *  - Cada escritura y cada rechazo quedan en la bitácora (BitacoraProcedimientos).
 * Cada método devuelve las filas del resultado del procedimiento.
 */
class ProcedimientosService
{
    /** Procedimientos que no cambian datos que muestre el panel. */
    private const SOLO_LECTURA = ['sp_mantenimiento', 'sp_auditoria_consistencia'];

    /** Connection y no ConnectionInterface: hace falta getPdo() para leer todos los resultados del CALL. */
    public function __construct(private ?Connection $conexion = null)
    {
        $this->conexion ??= DB::connection();
    }

    // --- Año académico, bimestres y días no laborables ------------------

    public function crearAnioAcademico(int $anio): array
    {
        return $this->llamar('sp_crear_anio_academico', [$anio]);
    }

    public function generarPeriodosJornada(int $anio): array
    {
        return $this->llamar('sp_generar_periodos_jornada', [$anio]);
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $bimestres  [1 => [inicio, fin], ..., 4 => [inicio, fin]]
     */
    public function configurarBimestresJornada(int $anio, int $idJornada, array $bimestres): array
    {
        $fechas = [];
        foreach ([1, 2, 3, 4] as $unidad) {
            $fechas[] = $bimestres[$unidad][0] ?? null;
            $fechas[] = $bimestres[$unidad][1] ?? null;
        }

        return $this->llamar('sp_configurar_bimestres_jornada', [$anio, $idJornada, ...$fechas]);
    }

    /** $idJornada null = todas las jornadas. */
    public function registrarDiaNoLaborable(?int $idJornada, string $fecha, string $tipo, string $motivo): array
    {
        return $this->llamar('sp_registrar_dia_no_laborable', [$idJornada, $fecha, $tipo, $motivo]);
    }

    /** $idJornada null = todas las jornadas con ese día vigente. */
    public function anularDiaNoLaborable(?int $idJornada, string $fecha, string $motivo): array
    {
        return $this->llamar('sp_anular_dia_no_laborable', [$idJornada, $fecha, $motivo, $this->usuario()]);
    }

    // --- Asignación docente ---------------------------------------------

    public function asignarDocente(int $idGradoSeccion, int $idDocente, string $fechaInicio, ?string $fechaFin = null, ?string $motivo = null): array
    {
        return $this->llamar('sp_asignar_docente', [$idGradoSeccion, $idDocente, $fechaInicio, $fechaFin, $motivo]);
    }

    public function cambiarDocente(int $idGradoSeccion, int $idDocenteNuevo, string $fechaCambio, ?string $motivo = null): array
    {
        return $this->llamar('sp_cambiar_docente', [$idGradoSeccion, $idDocenteNuevo, $fechaCambio, $motivo]);
    }

    public function quitarDocente(int $idGradoSeccion, string $fechaFin, ?string $motivo = null): array
    {
        return $this->llamar('sp_quitar_docente', [$idGradoSeccion, $fechaFin, $motivo]);
    }

    public function cancelarAsignacionDocente(int $idAsignacion, ?string $motivo = null): array
    {
        return $this->llamar('sp_cancelar_asignacion_docente', [$idAsignacion, $motivo]);
    }

    // --- Matrícula --------------------------------------------------------

    public function inscribirEstudiante(int $idEstudiante, int $idGradoSeccion, string $fechaInicio, ?string $observacion = null): array
    {
        return $this->llamar('sp_inscribir_estudiante', [$idEstudiante, $idGradoSeccion, $fechaInicio, $observacion, $this->usuario()]);
    }

    public function trasladarEstudiante(int $idEstudiante, int $idGradoSeccionDestino, string $fechaTraslado, ?string $motivo = null): array
    {
        return $this->llamar('sp_trasladar_estudiante', [$idEstudiante, $idGradoSeccionDestino, $fechaTraslado, $motivo, $this->usuario()]);
    }

    public function retirarEstudiante(int $idEstudiante, string $fechaRetiro, ?string $motivo = null, bool $desactivar = false): array
    {
        return $this->llamar('sp_retirar_estudiante', [$idEstudiante, $fechaRetiro, $motivo, (int) $desactivar, $this->usuario()]);
    }

    // --- Asistencia -------------------------------------------------------

    /** $metodo: 'QR' o 'Manual'. $fechaHora null = la hora de la base (fn_ahora). */
    public function registrarAsistencia(int $idEstudiante, ?string $fechaHora, string $metodo, ?string $observacion = null): array
    {
        return $this->llamar('sp_registrar_asistencia', [$idEstudiante, $fechaHora, $metodo, $observacion, $this->usuario()]);
    }

    /** $hora null = Ausente. */
    public function corregirAsistencia(int $idAsistencia, ?string $hora, ?string $observacion, string $motivo): array
    {
        return $this->llamar('sp_corregir_asistencia', [$idAsistencia, $hora, $observacion, $motivo, $this->usuario()]);
    }

    public function cerrarAsistenciaDia(int $idJornada, string $fecha): array
    {
        return $this->llamar('sp_cerrar_asistencia_dia', [$idJornada, $fecha, $this->usuario()]);
    }

    public function cerrarAsistenciaPendiente(): array
    {
        return $this->llamar('sp_cerrar_asistencia_pendiente');
    }

    // --- Suspensiones -----------------------------------------------------

    /**
     * $idSolicitud: la incidencia aprobada que la originó, si la hay (solo
     * Disciplinaria). $tipo: 'Disciplinaria' o 'Justificada'; $motivo, solo
     * en las justificadas: 'Médico', 'Familiar' u 'Otro'.
     */
    public function registrarSuspension(int $idEstudiante, string $fechaInicio, string $fechaFin, string $comentario, ?int $idSolicitud = null, string $tipo = 'Disciplinaria', ?string $motivo = null): array
    {
        return $this->llamar('sp_registrar_suspension', [$idEstudiante, $fechaInicio, $fechaFin, $comentario, $idSolicitud, $tipo, $motivo, $this->usuario()]);
    }

    /** $fechaRegreso null = hoy. Si la suspensión no había empezado, queda anulada. */
    public function levantarSuspension(int $idSuspension, ?string $fechaRegreso, string $motivo): array
    {
        return $this->llamar('sp_levantar_suspension', [$idSuspension, $fechaRegreso, $motivo, $this->usuario()]);
    }

    // --- Justificaciones --------------------------------------------------

    /** $documento: ruta del objeto en el bucket privado, nunca una URL pública. */
    public function solicitarJustificacion(int $idAsistencia, string $tipo, string $descripcion, ?string $documento = null): array
    {
        return $this->llamar('sp_solicitar_justificacion', [$idAsistencia, $tipo, $descripcion, $documento, $this->usuario()]);
    }

    public function resolverJustificacion(int $idJustificacion, bool $aprobar, ?string $comentario = null): array
    {
        return $this->llamar('sp_resolver_justificacion', [$idJustificacion, (int) $aprobar, $comentario, $this->usuario()]);
    }

    // --- Control actitudinal ----------------------------------------------

    public function inicializarActitudinalPeriodo(int $idPeriodo): array
    {
        return $this->llamar('sp_inicializar_actitudinal_periodo', [$idPeriodo]);
    }

    public function solicitarIncidenciaActitudinal(int $idEstudiante, int $idCategoria, float|string $puntos, string $fechaIncidencia, string $descripcion): array
    {
        return $this->llamar('sp_solicitar_incidencia_actitudinal', [$idEstudiante, $idCategoria, $puntos, $fechaIncidencia, $descripcion, $this->usuario()]);
    }

    public function resolverIncidenciaActitudinal(int $idSolicitud, bool $aprobar, ?string $comentario = null): array
    {
        return $this->llamar('sp_resolver_incidencia_actitudinal', [$idSolicitud, (int) $aprobar, $comentario, $this->usuario()]);
    }

    // --- Mantenimiento ----------------------------------------------------

    public function mantenimiento(): array
    {
        return $this->llamar('sp_mantenimiento');
    }

    public function auditoriaConsistencia(): array
    {
        return $this->llamar('sp_auditoria_consistencia');
    }

    // ---------------------------------------------------------------------

    /**
     * Ejecuta CALL y devuelve las filas del primer resultado con columnas.
     * Lee todos los resultados para dejar libre la conexión.
     *
     * @return list<array<string, mixed>>
     */
    protected function llamar(string $procedimiento, array $parametros = []): array
    {
        if ($this->conexion->transactionLevel() > 0) {
            throw new LogicException("{$procedimiento} maneja su propia transacción; no lo llame dentro de DB::transaction().");
        }

        $marcadores = implode(', ', array_fill(0, count($parametros), '?'));
        $bitacora = app(BitacoraProcedimientos::class);
        $antes = $bitacora->antes($procedimiento, $parametros);

        try {
            $sentencia = $this->conexion->getPdo()->prepare("CALL {$procedimiento}({$marcadores})");

            foreach (array_values($parametros) as $i => $valor) {
                $sentencia->bindValue($i + 1, $valor, match (true) {
                    $valor === null => PDO::PARAM_NULL,
                    is_int($valor) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                });
            }

            $sentencia->execute();

            $filas = null;
            do {
                if ($sentencia->columnCount() > 0) {
                    $resultado = $sentencia->fetchAll(PDO::FETCH_ASSOC);
                    $filas ??= $resultado;
                }
            } while ($sentencia->nextRowset());

            $sentencia->closeCursor();

            if (! in_array($procedimiento, self::SOLO_LECTURA, true)) {
                TiempoReal::cambioEnMysql();
            }

            $bitacora->exito($procedimiento, $parametros, $filas ?? [], $antes);

            return $filas ?? [];
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? $e->getCode()) === '45000') {
                $mensaje = $e->errorInfo[2] ?? $e->getMessage();
                $bitacora->rechazo($procedimiento, $parametros, $mensaje);

                throw new ProcedimientoException($mensaje, $procedimiento, $e);
            }

            throw $e;
        }
    }

    protected function usuario(): string
    {
        $correo = User::actual()?->email;

        if (blank($correo)) {
            throw new LogicException('Se necesita un usuario autenticado para llamar a los procedimientos.');
        }

        return mb_strtolower($correo);
    }
}
