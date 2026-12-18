<?php

namespace App\Enums;

/**
 * Qué clase de movimiento es cada fila de la bitácora. El apartado y el
 * nivel salen del tipo; el nivel se puede subir al registrar (una
 * sincronización con Neo4j que falla queda como error).
 */
enum TipoBitacora: string
{
    // Administración y docentes
    case SesionIniciada = 'sesion.iniciada';
    case UsuarioCreado = 'usuario.creado';
    case UsuarioEditado = 'usuario.editado';
    case UsuarioDesactivado = 'usuario.desactivado';
    case UsuarioEliminado = 'usuario.eliminado';
    case UsuarioReactivado = 'usuario.reactivado';
    case PermisosRol = 'permisos.rol';
    case DocenteAsignado = 'docente.asignado';
    case DocenteCambiado = 'docente.cambiado';
    case DocenteQuitado = 'docente.quitado';
    case AsignacionCancelada = 'docente.cancelado';
    case IncidenciaSolicitada = 'incidencia.solicitada';
    case IncidenciaAprobada = 'incidencia.aprobada';
    case IncidenciaRechazada = 'incidencia.rechazada';
    case JustificacionSolicitada = 'justificacion.solicitada';
    case JustificacionAprobada = 'justificacion.aprobada';
    case JustificacionRechazada = 'justificacion.rechazada';
    case DiaCerrado = 'asistencia.cierre';
    case Calendario = 'calendario';
    case Estructura = 'estructura';

    // Estudiantes
    case EstudianteCreado = 'estudiante.creado';
    case EstudianteEditado = 'estudiante.editado';
    case EstudianteEstado = 'estudiante.estado';
    case EstudianteEliminado = 'estudiante.eliminado';
    case Inscripcion = 'estudiante.inscrito';
    case Traslado = 'estudiante.trasladado';
    case Retiro = 'estudiante.retirado';
    case Actitudinal = 'estudiante.actitudinal';
    case AsistenciaCorregida = 'asistencia.corregida';
    case AsistenciaJustificada = 'asistencia.justificada';
    case Suspension = 'estudiante.suspendido';
    case SuspensionLevantada = 'estudiante.suspension_levantada';

    // Sistema
    case ErrorAplicacion = 'error.aplicacion';
    case ErrorBaseDatos = 'error.base_datos';
    case ErrorNavegador = 'error.navegador';
    case QrNoReconocido = 'qr.no_reconocido';
    case CamaraQr = 'qr.camara';
    case RegistroFallido = 'asistencia.fallida';
    case OperacionRechazada = 'operacion.rechazada';
    case CargaExcel = 'carga.excel';
    case Neo4j = 'neo4j';
    case Mantenimiento = 'mantenimiento';
    case Respaldo = 'respaldo';
    case AccesoFallido = 'sesion.fallida';

    public function apartado(): ApartadoBitacora
    {
        return match ($this) {
            self::EstudianteCreado, self::EstudianteEditado, self::EstudianteEstado, self::EstudianteEliminado,
            self::Inscripcion, self::Traslado, self::Retiro, self::Actitudinal,
            self::AsistenciaCorregida, self::AsistenciaJustificada,
            self::Suspension, self::SuspensionLevantada => ApartadoBitacora::Estudiantes,

            self::ErrorAplicacion, self::ErrorBaseDatos, self::ErrorNavegador, self::QrNoReconocido,
            self::CamaraQr, self::RegistroFallido, self::OperacionRechazada, self::CargaExcel,
            self::Neo4j, self::Mantenimiento, self::Respaldo, self::AccesoFallido => ApartadoBitacora::Sistema,

            default => ApartadoBitacora::Administracion,
        };
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::SesionIniciada => 'Inicio de sesión',
            self::UsuarioCreado => 'Usuario creado',
            self::UsuarioEditado => 'Usuario modificado',
            self::UsuarioDesactivado => 'Usuario desactivado',
            self::UsuarioEliminado => 'Usuario eliminado',
            self::UsuarioReactivado => 'Usuario reactivado',
            self::PermisosRol => 'Permisos por rol',
            self::DocenteAsignado => 'Docente agregado a sección',
            self::DocenteCambiado => 'Cambio de docente',
            self::DocenteQuitado => 'Docente quitado de sección',
            self::AsignacionCancelada => 'Asignación cancelada',
            self::IncidenciaSolicitada => 'Incidencia solicitada',
            self::IncidenciaAprobada => 'Incidencia aprobada',
            self::IncidenciaRechazada => 'Incidencia rechazada',
            self::JustificacionSolicitada => 'Justificación solicitada',
            self::JustificacionAprobada => 'Justificación aprobada',
            self::JustificacionRechazada => 'Justificación rechazada',
            self::DiaCerrado => 'Cierre de día',
            self::Calendario => 'Calendario académico',
            self::Estructura => 'Estructura académica',
            self::EstudianteCreado => 'Estudiante agregado',
            self::EstudianteEditado => 'Datos modificados',
            self::EstudianteEstado => 'Activado o desactivado',
            self::EstudianteEliminado => 'Estudiante eliminado',
            self::Inscripcion => 'Inscripción',
            self::Traslado => 'Cambio de sección',
            self::Retiro => 'Retiro',
            self::Actitudinal => 'Cambio en actitudinal',
            self::AsistenciaCorregida => 'Asistencia corregida',
            self::AsistenciaJustificada => 'Asistencia justificada',
            self::Suspension => 'Suspensión',
            self::SuspensionLevantada => 'Suspensión levantada o anulada',
            self::ErrorAplicacion => 'Error de la aplicación',
            self::ErrorBaseDatos => 'Falla de la base de datos',
            self::ErrorNavegador => 'Error en el navegador',
            self::QrNoReconocido => 'QR no reconocido',
            self::CamaraQr => 'Falla de la cámara',
            self::RegistroFallido => 'Registro fallido',
            self::OperacionRechazada => 'Operación rechazada',
            self::CargaExcel => 'Carga desde Excel',
            self::Neo4j => 'Neo4j',
            self::Mantenimiento => 'Mantenimiento',
            self::Respaldo => 'Respaldo',
            self::AccesoFallido => 'Acceso fallido',
        };
    }

    /** info, aviso o error. */
    public function nivel(): string
    {
        return match ($this) {
            self::ErrorAplicacion, self::ErrorBaseDatos, self::ErrorNavegador => 'error',
            self::QrNoReconocido, self::CamaraQr, self::RegistroFallido, self::OperacionRechazada,
            self::CargaExcel, self::AccesoFallido => 'aviso',
            default => 'info',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::UsuarioCreado, self::UsuarioReactivado, self::DocenteAsignado, self::IncidenciaAprobada, self::JustificacionAprobada,
            self::EstudianteCreado, self::Inscripcion, self::AsistenciaJustificada => 'success',
            self::UsuarioDesactivado, self::DocenteQuitado, self::AsignacionCancelada, self::EstudianteEstado,
            self::Retiro, self::Suspension, self::QrNoReconocido, self::CamaraQr, self::RegistroFallido,
            self::OperacionRechazada, self::CargaExcel, self::AccesoFallido => 'warning',
            self::UsuarioEliminado, self::IncidenciaRechazada, self::JustificacionRechazada, self::EstudianteEliminado,
            self::ErrorAplicacion, self::ErrorBaseDatos, self::ErrorNavegador => 'danger',
            self::UsuarioEditado, self::PermisosRol, self::DocenteCambiado, self::IncidenciaSolicitada, self::JustificacionSolicitada,
            self::EstudianteEditado, self::Traslado, self::Actitudinal, self::AsistenciaCorregida,
            self::SuspensionLevantada => 'info',
            default => 'gray',
        };
    }

    /** @return array<string, string> valor => etiqueta */
    public static function opciones(ApartadoBitacora $apartado): array
    {
        $opciones = [];
        foreach ($apartado->tipos() as $tipo) {
            $opciones[$tipo->value] = $tipo->etiqueta();
        }

        return $opciones;
    }
}
