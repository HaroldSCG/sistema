<?php

namespace App\Services;

use App\Enums\Permiso;
use App\Enums\Rol;
use App\Enums\TipoBitacora;
use App\Support\Bitacora;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos que se le suman a cada rol en Usuarios y roles > Permisos por
 * rol. Los de Permiso::rolesBase() no se guardan: van siempre y no se
 * pueden quitar. Lo sumado vive en role_has_permissions.
 */
class PermisosRolService
{
    /**
     * Permisos de cada rol configurable, base y sumados.
     *
     * @return array<string, list<string>> nombre del rol => valores de Permiso
     */
    public function actuales(): array
    {
        $sumados = $this->sumados();
        $resultado = [];

        foreach (Permiso::rolesConfigurables() as $rol) {
            $resultado[$rol->value] = array_values(array_filter(
                Permiso::valores(),
                fn (string $valor) => Permiso::from($valor)->esBase($rol) || in_array($valor, $sumados[$rol->value] ?? [], true),
            ));
        }

        return $resultado;
    }

    /**
     * Guarda lo marcado. Lo que es base se ignora (no se guarda ni se quita);
     * los roles que no son configurables tampoco se tocan.
     *
     * @param  array<string, list<string>|null>  $porRol  nombre del rol => valores de Permiso marcados
     */
    public function guardar(array $porRol): void
    {
        $antes = $this->sumados();

        DB::transaction(function () use ($porRol) {
            foreach (Permiso::rolesConfigurables() as $rol) {
                $marcados = array_values(array_filter(
                    array_unique((array) ($porRol[$rol->value] ?? [])),
                    fn ($valor) => is_string($valor)
                        && ($permiso = Permiso::tryFrom($valor)) !== null
                        && ! $permiso->esBase($rol),
                ));

                $modelo = Role::findOrCreate($rol->value, 'web');
                $modelo->syncPermissions(array_map(
                    fn (string $valor) => Permission::findOrCreate($valor, 'web'),
                    $marcados,
                ));
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->anotar($antes, $this->sumados());
    }

    /**
     * Solo lo sumado (sin los base) de cada rol configurable.
     *
     * @return array<string, list<string>>
     */
    public function sumados(): array
    {
        $roles = Role::query()
            ->whereIn('name', array_map(fn (Rol $rol) => $rol->value, Permiso::rolesConfigurables()))
            ->with('permissions')
            ->get();

        $resultado = [];
        foreach ($roles as $modelo) {
            $rol = Rol::from($modelo->name);
            $resultado[$modelo->name] = $modelo->permissions
                ->pluck('name')
                ->filter(fn ($valor) => ($permiso = Permiso::tryFrom($valor)) !== null && ! $permiso->esBase($rol))
                ->sort()
                ->values()
                ->all();
        }

        return $resultado;
    }

    /**
     * @param  array<string, list<string>>  $antes
     * @param  array<string, list<string>>  $despues
     */
    protected function anotar(array $antes, array $despues): void
    {
        $cambios = [];

        foreach (Permiso::rolesConfigurables() as $rol) {
            $previos = $antes[$rol->value] ?? [];
            $nuevos = $despues[$rol->value] ?? [];

            foreach (array_diff($nuevos, $previos) as $valor) {
                $cambios[] = "{$rol->value}: se agregó «".Permiso::from($valor)->etiqueta().'»';
            }
            foreach (array_diff($previos, $nuevos) as $valor) {
                $cambios[] = "{$rol->value}: se quitó «".Permiso::from($valor)->etiqueta().'»';
            }
        }

        if ($cambios === []) {
            return;
        }

        Bitacora::registrar(TipoBitacora::PermisosRol, 'Se cambiaron los permisos por rol', ['Cambios' => $cambios]);
    }
}
