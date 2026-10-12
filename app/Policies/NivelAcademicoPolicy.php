<?php

namespace App\Policies;

use App\Models\User;

/** Los 4 niveles son fijos: solo se edita el nombre. */
class NivelAcademicoPolicy extends ConfiguracionPolicy
{
    public function create(User $actor): bool
    {
        return false;
    }
}
