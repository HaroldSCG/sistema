<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dia_no_laborable_jornada — Tabla protegida: solo lectura; se escribe con los sp_*. */
class DiaNoLaborableJornada extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Dia_no_laborable_jornada';

    protected $primaryKey = 'ID_dia_no_laborable';

    protected function casts(): array
    {
        return [
            'Fecha' => 'date',
            'Estado' => 'integer',
            'Fecha_anulacion' => 'datetime',
        ];
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class, 'ID_jornada', 'ID_jornada');
    }
}
