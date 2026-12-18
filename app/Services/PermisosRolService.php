<?php

namespace App\Services;

use App\Enums\Permiso;
use App\Enums\TipoBitacora;
use App\Support\Bitacora;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos que se le suman a cada columna (rol o docente guía) en Usuarios y
 * roles > Permisos por rol. Los de base (Permiso::columnasBase()) no se
 * guardan: van siempre y no se pueden quitar. Lo sumado vive en
 * role_has_permissions; el docente guía usa un rol de spatie llamado
 * Permiso::DOCENTE que nadie tiene asignado.
 */
class PermisosRolService
{
    /**
     * Lo marcado en la cuadrícula: base y sumados, por columna.
     *
     * @return array<string, list<string>> nombre de la columna => valores de Permiso
     */
    public function actuales(): array
    {
        $sumados = $this->sumados();
        $resultado = [];

        foreach (Permiso::columnas() as $columna) {
            $resultado[$columna] = array_values(array_map(
                fn (Permiso $p) => $p->value,
                array_filter(
                    Permiso::cases(),
                    fn (Permiso $p) => $p->esBase($columna) || in_array($p->value, $sumados[$columna] ?? [], true),
                ),
            ));
        }

        return $resultado;
    }

    /**
     * Guarda lo marcado. Lo que es base o no se puede sumar en esa columna
     * se ignora.
     *
     * @param  array<string, list<string>|null>  $porColumna  nombre de la columna => valores de Permiso marcados
     */
    public function guardar(array $porColumna): void
    {
        $antes = $this->sumados();

        DB::transaction(function () use ($porColumna) {
            foreach (Permiso::columnasConfigurables() as $columna) {
                $marcados = array_values(array_filter(
                    array_unique((array) ($porColumna[$columna] ?? [])),
                    fn ($valor) => is_string($valor)
                        && ($permiso = Permiso::tryFrom($valor)) !== null
                        && $permiso->configurable($columna),
                ));

                Role::findOrCreate($columna, 'web')->syncPermissions(array_map(
                    fn (string $valor) => Permission::findOrCreate($valor, 'web'),
                    $marcados,
                ));
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Once::flush();

        $this->anotar($antes, $this->sumados());
    }

    /**
     * Solo lo sumado (sin lo de base) de cada columna configurable.
     *
     * @return array<string, list<string>>
     */
    public function sumados(): array
    {
        $roles = Role::query()
            ->whereIn('name', Permiso::columnasConfigurables())
            ->with('permissions')
            ->get();

        $resultado = [];
        foreach ($roles as $modelo) {
            $resultado[$modelo->name] = $modelo->permissions
                ->pluck('name')
                ->filter(fn ($valor) => Permiso::tryFrom($valor)?->configurable($modelo->name) ?? false)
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

        foreach (Permiso::columnasConfigurables() as $columna) {
            $previos = $antes[$columna] ?? [];
            $nuevos = $despues[$columna] ?? [];

            foreach (array_diff($nuevos, $previos) as $valor) {
                $cambios[] = "{$columna}: se agregó «".Permiso::from($valor)->etiqueta().'»';
            }
            foreach (array_diff($previos, $nuevos) as $valor) {
                $cambios[] = "{$columna}: se quitó «".Permiso::from($valor)->etiqueta().'»';
            }
        }

        if ($cambios === []) {
            return;
        }

        Bitacora::registrar(TipoBitacora::PermisosRol, 'Se cambiaron los permisos por rol', ['Cambios' => $cambios]);
    }
}
