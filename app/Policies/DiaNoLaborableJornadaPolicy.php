<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Se registran y anulan solo por procedimiento; la tabla no se edita. */
class DiaNoLaborableJornadaPolicy extends ConfiguracionPolicy
{
    public function update(User $actor, Model $registro): bool
    {
        return false;
    }
}
