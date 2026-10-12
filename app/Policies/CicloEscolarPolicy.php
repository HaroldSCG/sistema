<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Los años se crean con sp_crear_anio_academico; no se editan. */
class CicloEscolarPolicy extends ConfiguracionPolicy
{
    public function update(User $actor, Model $registro): bool
    {
        return false;
    }
}
