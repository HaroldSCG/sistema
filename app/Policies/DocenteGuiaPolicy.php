<?php

namespace App\Policies;

use App\Models\DocenteGuia;
use App\Models\User;
use App\Support\Alcance;

/**
 * Docentes guía: solo lectura para los roles de gestión. Un docente nace y
 * se desactiva desde Usuarios (UsuarioDocenteService), nunca aquí.
 */
class DocenteGuiaPolicy
{
    public function viewAny(User $actor): bool
    {
        return Alcance::veTodo($actor);
    }

    public function view(User $actor, DocenteGuia $docente): bool
    {
        return Alcance::veTodo($actor);
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function update(User $actor, DocenteGuia $docente): bool
    {
        return false;
    }

    public function delete(User $actor, DocenteGuia $docente): bool
    {
        return false;
    }

    public function deleteAny(User $actor): bool
    {
        return false;
    }
}
