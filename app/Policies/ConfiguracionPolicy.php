<?php

namespace App\Policies;

use App\Enums\Permiso;
use App\Models\User;
use App\Support\Alcance;
use Illuminate\Database\Eloquent\Model;

/**
 * Calendario y estructura académica: "Configurar año, calendario y
 * estructura" es de Superadmin y Administrador
 * (más los roles a los que se les sume el permiso Configuracion). Nada se elimina salvo que
 * la política del modelo lo permita.
 */
abstract class ConfiguracionPolicy
{
    public static function permitido(?User $usuario): bool
    {
        return Alcance::puede($usuario, Permiso::Configuracion);
    }

    public function viewAny(User $actor): bool
    {
        return static::permitido($actor);
    }

    public function view(User $actor, Model $registro): bool
    {
        return static::permitido($actor);
    }

    public function create(User $actor): bool
    {
        return static::permitido($actor);
    }

    public function update(User $actor, Model $registro): bool
    {
        return static::permitido($actor);
    }

    public function delete(User $actor, Model $registro): bool
    {
        return false;
    }

    public function deleteAny(User $actor): bool
    {
        return false;
    }
}
