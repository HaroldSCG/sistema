<?php

namespace App\Policies;

use App\Models\GradoSeccion;
use App\Models\User;
use App\Services\SeccionesService;
use Illuminate\Database\Eloquent\Model;

/**
 * Una sección con estudiantes o docentes ya no cambia de estructura (el
 * trigger lo rechazaría) ni se elimina; antes de eso se edita libremente.
 */
class GradoSeccionPolicy extends ConfiguracionPolicy
{
    public function update(User $actor, Model $registro): bool
    {
        /** @var GradoSeccion $registro */
        return static::permitido($actor) && ! SeccionesService::tieneDependientes($registro);
    }

    public function delete(User $actor, Model $registro): bool
    {
        /** @var GradoSeccion $registro */
        return static::permitido($actor) && ! SeccionesService::tieneDependientes($registro);
    }
}
