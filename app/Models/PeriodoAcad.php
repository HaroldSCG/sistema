<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Periodo_acad — Tabla protegida: solo lectura; se escribe con los sp_*. */
class PeriodoAcad extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Periodo_acad';

    protected $primaryKey = 'ID_periodo';

    protected function casts(): array
    {
        return [
            'Fecha_creacion' => 'datetime',
        ];
    }

    public function ciclo(): BelongsTo
    {
        return $this->belongsTo(CicloEscolar::class, 'Anio', 'Anio');
    }

    public function periodosJornada(): HasMany
    {
        return $this->hasMany(PeriodoJornada::class, 'ID_periodo', 'ID_periodo');
    }
}
