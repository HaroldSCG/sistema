<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Justificacion_inasistencia — Tabla protegida: solo lectura; se escribe con los sp_*. */
class JustificacionInasistencia extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Justificacion_inasistencia';

    protected $primaryKey = 'ID_justificacion';

    protected function casts(): array
    {
        return [
            'Estado_justificacion' => 'integer',
            'Fecha_registro' => 'datetime',
            'Fecha_resolucion' => 'datetime',
        ];
    }

    public function asistencia(): BelongsTo
    {
        return $this->belongsTo(Asistencia::class, 'ID_asistencia', 'ID_asistencia');
    }
}
