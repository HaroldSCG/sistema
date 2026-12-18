<?php

namespace App\Enums;

/**
 * Lo que puede hacer cada rol. Cada permiso trae sus columnas base (los
 * roles de la matriz del plan y, para lo de sus secciones, el docente
 * guía): esas lo tienen siempre y no se les puede quitar. En Usuarios y
 * roles > Permisos por rol se le puede sumar a otras columnas; eso queda en
 * las tablas de spatie/laravel-permission (role_has_permissions) con el
 * valor del caso como nombre del permiso. El docente guía no es un rol
 * (ver Rol): lo suyo se guarda en un rol de spatie llamado como DOCENTE que
 * no se le asigna a nadie.
 */
enum Permiso: string
{
    /** Nombre de la columna (y del rol de spatie) del docente guía. */
    public const DOCENTE = 'Docente guía';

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

    // Lo del docente guía: va con sus secciones asignadas, así que solo
    // aplica a esa columna (los demás roles ya lo ven todo con Consulta).
    case SusSecciones = 'sus_secciones';
    case PasarListaSusSecciones = 'pasar_lista_sus_secciones';
    case IncidenciasSusSecciones = 'incidencias_sus_secciones';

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
            self::SusSecciones => 'Ver fichas, asistencia, punteo y reportes de sus secciones',
            self::PasarListaSusSecciones => 'Pasar lista en sus secciones',
            self::IncidenciasSusSecciones => 'Solicitar incidencias de sus secciones',
        };
    }

    /**
     * Columnas que lo tienen siempre: nombres de Rol y DOCENTE.
     *
     * @return list<string>
     */
    public function columnasBase(): array
    {
        if ($this->soloDocente()) {
            return [self::DOCENTE];
        }

        $roles = match ($this) {
            self::Consulta => [Rol::Superadmin, Rol::Administrador, Rol::Direccion, Rol::Secretaria],
            self::Matricula, self::Asistencia => [Rol::Superadmin, Rol::Administrador, Rol::Secretaria],
            self::Incidencia, self::Analitica, self::EncabezadoReportes => [Rol::Superadmin, Rol::Administrador, Rol::Direccion],
            default => [Rol::Superadmin, Rol::Administrador],
        };

        return array_map(fn (Rol $rol) => $rol->value, $roles);
    }

    /**
     * Roles de la matriz que lo tienen siempre (sin el docente guía).
     *
     * @return list<Rol>
     */
    public function rolesBase(): array
    {
        return array_values(array_filter(array_map(fn (string $c) => Rol::tryFrom($c), $this->columnasBase())));
    }

    public function esBase(string $columna): bool
    {
        return in_array($columna, $this->columnasBase(), true);
    }

    /** Va con las secciones asignadas: solo tiene sentido para el docente guía. */
    public function soloDocente(): bool
    {
        return in_array($this, [self::SusSecciones, self::PasarListaSusSecciones, self::IncidenciasSusSecciones], true);
    }

    /** Se puede marcar o desmarcar en esa columna. */
    public function configurable(string $columna): bool
    {
        return ! $this->esBase($columna) && ! $this->soloDocente();
    }

    /**
     * Columnas de la cuadrícula, en orden: clave del formulario => nombre.
     * Lector QR no va: es una cuenta técnica que solo escanea.
     *
     * @return array<string, string>
     */
    public static function columnas(): array
    {
        return [
            'superadmin' => Rol::Superadmin->value,
            'administrador' => Rol::Administrador->value,
            'direccion' => Rol::Direccion->value,
            'secretaria' => Rol::Secretaria->value,
            'docente' => self::DOCENTE,
        ];
    }

    /**
     * Columnas donde algo se puede sumar (Superadmin y Administrador ya
     * tienen todo).
     *
     * @return list<string>
     */
    public static function columnasConfigurables(): array
    {
        return array_values(array_filter(
            self::columnas(),
            fn (string $columna) => array_filter(self::cases(), fn (self $p) => $p->configurable($columna)) !== [],
        ));
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_map(fn (self $permiso) => $permiso->value, self::cases());
    }
}
