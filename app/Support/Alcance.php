<?php

namespace App\Support;

use App\Enums\Permiso;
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
    /** @param  list<Rol>  $roles */
    public static function tieneRol(?User $usuario, array $roles): bool
    {
        return (bool) $usuario?->hasAnyRole(array_map(fn (Rol $rol) => $rol->value, $roles));
    }

    /**
     * Tiene el permiso: por uno de sus roles base (fijos) o porque en
     * Usuarios y roles > Permisos por rol se le sumó a uno de sus roles.
     */
    public static function puede(?User $usuario, Permiso $permiso): bool
    {
        if (! $usuario) {
            return false;
        }

        if (self::tieneRol($usuario, $permiso->rolesBase())) {
            return true;
        }

        $configurables = array_map(fn (Rol $rol) => $rol->value, Permiso::rolesConfigurables());

        return $usuario->roles
            ->whereIn('name', $configurables)
            ->contains(fn ($rol) => $rol->permissions->contains('name', $permiso->value));
    }

    public static function veTodo(?User $usuario): bool
    {
        return self::puede($usuario, Permiso::Consulta);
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

    /** Solicita incidencias actitudinales: el permiso Incidencia o ser docente guía activo. */
    public static function solicitaIncidencias(?User $usuario): bool
    {
        return self::puede($usuario, Permiso::Incidencia) || (bool) $usuario?->esDocenteActivo();
    }

    /**
     * Secciones donde el usuario puede solicitar incidencias: null = todas
     * (Permiso::Incidencia); si no, las del docente.
     *
     * @return list<int>|null
     */
    public static function seccionesIncidencia(?User $usuario): ?array
    {
        return self::puede($usuario, Permiso::Incidencia) ? null : self::seccionesDocente($usuario);
    }
}
