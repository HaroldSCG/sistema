<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Asistencia — Tabla protegida: solo lectura; se escribe con los sp_*. */
class Asistencia extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Asistencia';

    protected $primaryKey = 'ID_asistencia';

    protected function casts(): array
    {
        return [
            'Fecha' => 'date',
            'Fecha_correccion' => 'datetime',
        ];
    }

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(Estudiante::class, 'ID_estudiante', 'ID_estudiante');
    }

    public function historial(): BelongsTo
    {
        return $this->belongsTo(HistorialEstudiante::class, 'ID_historial', 'ID_historial');
    }

    public function estado(): BelongsTo
    {
        return $this->belongsTo(EstadoAsistencia::class, 'ID_estado', 'ID_estado');
    }

    public function justificaciones(): HasMany
    {
        return $this->hasMany(JustificacionInasistencia::class, 'ID_asistencia', 'ID_asistencia');
    }
}
