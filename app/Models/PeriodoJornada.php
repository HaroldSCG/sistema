<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Periodo_jornada — Tabla protegida: solo lectura; se escribe con los sp_*. */
class PeriodoJornada extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Periodo_jornada';

    protected $primaryKey = 'ID_periodo_jornada';

    protected function casts(): array
    {
        return [
            'Fecha_inicio' => 'date',
            'Fecha_fin' => 'date',
        ];
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoAcad::class, 'ID_periodo', 'ID_periodo');
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class, 'ID_jornada', 'ID_jornada');
    }
}
