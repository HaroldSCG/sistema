<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bitacora_actitudinal — Tabla protegida: solo lectura; se escribe con los sp_*. */
class BitacoraActitudinal extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Bitacora_actitudinal';

    protected $primaryKey = 'ID_bitacora';

    protected function casts(): array
    {
        return [
            'Puntos' => 'decimal:2',
            'Punteo_anterior' => 'decimal:2',
            'Punteo_nuevo' => 'decimal:2',
            'Fecha_movimiento' => 'datetime',
        ];
    }

    public function actitudinal(): BelongsTo
    {
        return $this->belongsTo(ActitudinalEst::class, 'ID_actitudinal', 'ID_actitudinal');
    }

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudActitudinal::class, 'ID_solicitud', 'ID_solicitud');
    }
}
