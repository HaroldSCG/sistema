<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\User;

/**
 * Usuarios, roles y condición de docente: solo Superadmin los cambia.
 * Administrador entra al módulo para ver la lista y editar Permisos por rol.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasAnyRole([Rol::Superadmin->value, Rol::Administrador->value]);
    }

    public function view(User $actor, User $usuario): bool
    {
        return $actor->esSuperadmin();
    }

    public function create(User $actor): bool
    {
        return $actor->esSuperadmin();
    }

    public function update(User $actor, User $usuario): bool
    {
        return $actor->esSuperadmin();
    }

    /** Regla 8: nunca el Superadmin ni quien alguna vez fue docente. */
    public function delete(User $actor, User $usuario): bool
    {
        return $actor->esSuperadmin()
            && ! $usuario->esSuperadmin()
            && ! $usuario->docente()->exists();
    }

    public function deleteAny(User $actor): bool
    {
        return false;
    }
}
