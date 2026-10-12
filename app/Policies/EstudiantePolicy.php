<?php

namespace App\Policies;

use App\Models\Estudiante;
use App\Models\User;
use App\Support\Alcance;
use Illuminate\Support\Facades\DB;

/**
 * Fichas: las ven los roles de gestión y el docente guía, este solo para
 * estudiantes con inscripción vigente en sus secciones. Editar, inscribir,
 * trasladar y retirar es de Superadmin, Administrador y Secretaría. Un
 * estudiante nunca se elimina: se retira o se desactiva.
 */
class EstudiantePolicy
{
    public function viewAny(User $actor): bool
    {
        return Alcance::veFichas($actor);
    }

    public function view(User $actor, Estudiante $estudiante): bool
    {
        if (Alcance::veTodo($actor)) {
            return true;
        }

        $secciones = Alcance::seccionesDocente($actor);

        return $secciones !== [] && DB::table('v_historial_estudiante')
            ->where('ID_estudiante', $estudiante->ID_estudiante)
            ->where('Vigente', 1)
            ->whereIn('ID_gradoseccion', $secciones)
            ->exists();
    }

    public function create(User $actor): bool
    {
        return Alcance::tieneRol($actor, Alcance::ROLES_MATRICULA);
    }

    public function update(User $actor, Estudiante $estudiante): bool
    {
        return Alcance::tieneRol($actor, Alcance::ROLES_MATRICULA);
    }

    /** Inscribir, trasladar, retirar, activar y desactivar. */
    public function matricular(User $actor, ?Estudiante $estudiante = null): bool
    {
        return Alcance::tieneRol($actor, Alcance::ROLES_MATRICULA);
    }

    public function delete(User $actor, Estudiante $estudiante): bool
    {
        return false;
    }

    public function deleteAny(User $actor): bool
    {
        return false;
    }
}
