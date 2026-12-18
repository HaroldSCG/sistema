<?php

namespace App\Enums;

/**
 * Lo que puede hacer cada rol. Cada permiso trae sus roles base (los de la
 * matriz del plan): esos lo tienen siempre y no se les puede quitar. En
 * Usuarios y roles > Permisos por rol se le puede sumar a otros roles; eso
 * queda en las tablas de spatie/laravel-permission (role_has_permissions)
 * con el valor del caso como nombre del permiso.
 */
enum Permiso: string
{
    case Consulta = 'consulta';
    case Matricula = 'matricula';
    case Asistencia = 'asistencia';
    case Cierre = 'cierre';
    case Asignacion = 'asignacion';
    case Configuracion = 'configuracion';
    case Incidencia = 'incidencia';
    case Analitica = 'analitica';
    case EncabezadoReportes = 'encabezado_reportes';
    case Bitacora = 'bitacora';
    case Mantenimiento = 'mantenimiento';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Consulta => 'Ver fichas y asistencia de todas las secciones',
            self::Matricula => 'Gestionar estudiantes (ficha, inscribir, trasladar, retirar)',
            self::Asistencia => 'Registrar y corregir asistencia a mano, escanear QR',
            self::Cierre => 'Cerrar días de asistencia y cerrar punteos',
            self::Asignacion => 'Asignar docentes a secciones',
            self::Configuracion => 'Configurar año, calendario y estructura académica',
            self::Incidencia => 'Resolver incidencias, suspensiones y plantillas',
            self::Analitica => 'Ver los tableros de analítica',
            self::EncabezadoReportes => 'Cambiar el encabezado de los reportes',
            self::Bitacora => 'Ver la bitácora',
            self::Mantenimiento => 'Mantenimiento, respaldos, auditoría y Neo4j',
        };
    }

    /**
     * Roles que lo tienen siempre.
     *
     * @return list<Rol>
     */
    public function rolesBase(): array
    {
        return match ($this) {
            self::Consulta => [Rol::Superadmin, Rol::Administrador, Rol::Direccion, Rol::Secretaria],
            self::Matricula, self::Asistencia => [Rol::Superadmin, Rol::Administrador, Rol::Secretaria],
            self::Incidencia, self::Analitica, self::EncabezadoReportes => [Rol::Superadmin, Rol::Administrador, Rol::Direccion],
            default => [Rol::Superadmin, Rol::Administrador],
        };
    }

    public function esBase(Rol $rol): bool
    {
        return in_array($rol, $this->rolesBase(), true);
    }

    /**
     * Roles a los que se les pueden sumar permisos: los que no los tienen
     * todos de base. Superadmin y Administrador ya los tienen todos, y Lector
     * QR es una cuenta técnica (solo escanea) que no recibe ninguno.
     *
     * @return list<Rol>
     */
    public static function rolesConfigurables(): array
    {
        return array_values(array_filter(
            Rol::cases(),
            fn (Rol $rol) => $rol !== Rol::LectorQr
                && array_filter(self::cases(), fn (self $permiso) => ! $permiso->esBase($rol)) !== [],
        ));
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_map(fn (self $permiso) => $permiso->value, self::cases());
    }
}
