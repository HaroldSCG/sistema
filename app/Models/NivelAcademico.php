<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Nivel_academico — Catálogo editable con Eloquent. */
class NivelAcademico extends ModeloBd
{
    protected $table = 'Nivel_academico';

    protected $primaryKey = 'ID_nivel';

    public function secciones(): HasMany
    {
        return $this->hasMany(GradoSeccion::class, 'ID_nivel', 'ID_nivel');
    }
}
