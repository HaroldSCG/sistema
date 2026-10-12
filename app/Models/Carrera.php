<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Carrera — Catálogo editable con Eloquent. */
class Carrera extends ModeloBd
{
    protected $table = 'Carrera';

    protected $primaryKey = 'ID_carrera';

    protected function casts(): array
    {
        return [
            'Estado' => 'integer',
        ];
    }

    public function secciones(): HasMany
    {
        return $this->hasMany(GradoSeccion::class, 'ID_carrera', 'ID_carrera');
    }
}
