<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Estudiante — Catálogo editable con Eloquent. */
class Estudiante extends ModeloBd
{
    protected $table = 'Estudiante';

    protected $primaryKey = 'ID_estudiante';

    protected function casts(): array
    {
        return [
            'Estado' => 'integer',
        ];
    }

    public function historial(): HasMany
    {
        return $this->hasMany(HistorialEstudiante::class, 'ID_estudiante', 'ID_estudiante');
    }

    public function asistencias(): HasMany
    {
        return $this->hasMany(Asistencia::class, 'ID_estudiante', 'ID_estudiante');
    }

    public function actitudinal(): HasMany
    {
        return $this->hasMany(ActitudinalEst::class, 'ID_estudiante', 'ID_estudiante');
    }
}
