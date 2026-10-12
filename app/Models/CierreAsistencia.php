<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cierre_asistencia — Tabla protegida: solo lectura; se escribe con los sp_*. */
class CierreAsistencia extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Cierre_asistencia';

    protected $primaryKey = 'ID_cierre';

    protected function casts(): array
    {
        return [
            'Fecha' => 'date',
            'Fecha_cierre' => 'datetime',
        ];
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class, 'ID_jornada', 'ID_jornada');
    }
}
