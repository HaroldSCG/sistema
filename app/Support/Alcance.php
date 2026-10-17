<?php

namespace App\Support;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Qué parte de los datos ve cada usuario según la matriz de permisos:
 * los roles de gestión ven todo; ser docente guía activo suma sus
 * secciones con asignación vigente (v_asignacion_docente, estado 1).
 */
final class Alcance
{
    /** Roles que ven fichas y asistencia de todas las secciones. */
    public const ROLES_CONSULTA = [Rol::Superadmin, Rol::Administrador, Rol::Direccion, Rol::Secretaria];

    /** Roles que gestionan estudiantes: ficha, inscribir, trasladar, retirar. */
    public const ROLES_MATRICULA = [Rol::Superadmin, Rol::Administrador, Rol::Secretaria];

    /** Roles que registran y corrigen asistencia a mano. */
    public const ROLES_ASISTENCIA = [Rol::Superadmin, Rol::Administrador, Rol::Secretaria];

    /** Roles que cierran días de asistencia. */
    public const ROLES_CIERRE = [Rol::Superadmin, Rol::Administrador];

    /** Roles que asignan docentes a secciones. */
    public const ROLES_ASIGNACION = [Rol::Superadmin, Rol::Administrador];

    /** Roles que ven y ejecutan el mantenimiento y la auditoría de consistencia. */
    public const ROLES_MANTENIMIENTO = [Rol::Superadmin, Rol::Administrador];

    /** Roles que ven la bitácora (administración, docentes, estudiantes y sistema). */
    public const ROLES_BITACORA = [Rol::Superadmin, Rol::Administrador];

    /** Roles que resuelven incidencias actitudinales y las solicitan para cualquier estudiante. */
    public const ROLES_INCIDENCIA = [Rol::Superadmin, Rol::Administrador, Rol::Direccion];

    /** Roles que ven los tableros de analítica (Neo4j). */
    public const ROLES_ANALITICA = [Rol::Superadmin, Rol::Administrador, Rol::Direccion];

    /** @param  list<Rol>  $roles */
    public static function tieneRol(?User $usuario, array $roles): bool
    {
        return (bool) $usuario?->hasAnyRole(array_map(fn (Rol $rol) => $rol->value, $roles));
    }

    public static function veTodo(?User $usuario): bool
    {
        return self::tieneRol($usuario, self::ROLES_CONSULTA);
    }

    /**
     * Secciones con asignación activa hoy del docente vinculado al usuario.
     *
     * @return list<int>
     */
    public static function seccionesDocente(?User $usuario): array
    {
        if (! $usuario?->esDocenteActivo()) {
            return [];
        }

        return DB::table('v_asignacion_docente')
            ->where('ID_usuario', $usuario->id)
            ->where('ID_estado_actual', 1)
            ->pluck('ID_gradoseccion')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Ve los estudiantes de la sección: un rol de consulta o ser su docente guía hoy. */
    public static function veSeccion(?User $usuario, int $idSeccion): bool
    {
        return self::veTodo($usuario) || in_array($idSeccion, self::seccionesDocente($usuario), true);
    }

    /** Cuenta técnica del kiosco: solo abre la pantalla de escaneo. */
    public static function esLectorQr(?User $usuario): bool
    {
        return self::tieneRol($usuario, [Rol::LectorQr]);
    }

    /** Ve fichas: un rol de consulta o ser docente guía activo. */
    public static function veFichas(?User $usuario): bool
    {
        return self::veTodo($usuario) || (bool) $usuario?->esDocenteActivo();
    }

    /** Solicita incidencias actitudinales: un rol de ROLES_INCIDENCIA o ser docente guía activo. */
    public static function solicitaIncidencias(?User $usuario): bool
    {
        return self::tieneRol($usuario, self::ROLES_INCIDENCIA) || (bool) $usuario?->esDocenteActivo();
    }

    /**
     * Secciones donde el usuario puede solicitar incidencias: null = todas
     * (ROLES_INCIDENCIA); si no, las del docente.
     *
     * @return list<int>|null
     */
    public static function seccionesIncidencia(?User $usuario): ?array
    {
        return self::tieneRol($usuario, self::ROLES_INCIDENCIA) ? null : self::seccionesDocente($usuario);
    }
}
