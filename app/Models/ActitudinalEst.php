<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Actitudinal_est — Tabla protegida: solo lectura; se escribe con los sp_*. */
class ActitudinalEst extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Actitudinal_est';

    protected $primaryKey = 'ID_actitudinal';

    protected function casts(): array
    {
        return [
            'Punteo_actual' => 'decimal:2',
        ];
    }

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(Estudiante::class, 'ID_estudiante', 'ID_estudiante');
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoAcad::class, 'ID_periodo', 'ID_periodo');
    }

    public function bitacora(): HasMany
    {
        return $this->hasMany(BitacoraActitudinal::class, 'ID_actitudinal', 'ID_actitudinal');
    }
}
