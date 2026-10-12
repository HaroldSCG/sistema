<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Jornada — Catálogo editable con Eloquent. */
class Jornada extends ModeloBd
{
    protected $table = 'Jornada';

    protected $primaryKey = 'ID_jornada';

    public function dias(): HasMany
    {
        return $this->hasMany(JornadaDia::class, 'ID_jornada', 'ID_jornada');
    }

    public function periodosJornada(): HasMany
    {
        return $this->hasMany(PeriodoJornada::class, 'ID_jornada', 'ID_jornada');
    }

    public function diasNoLaborables(): HasMany
    {
        return $this->hasMany(DiaNoLaborableJornada::class, 'ID_jornada', 'ID_jornada');
    }

    public function secciones(): HasMany
    {
        return $this->hasMany(GradoSeccion::class, 'ID_jornada', 'ID_jornada');
    }
}
