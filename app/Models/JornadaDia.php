<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jornada_dia — Catálogo editable con Eloquent. */
class JornadaDia extends ModeloBd
{
    protected $table = 'Jornada_dia';

    protected $primaryKey = 'ID_jornada_dia';

    protected function casts(): array
    {
        return [
            'Dia_semana' => 'integer',
            'Activo' => 'integer',
        ];
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class, 'ID_jornada', 'ID_jornada');
    }
}
