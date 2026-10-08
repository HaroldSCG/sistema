<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solicitud_actitudinal — Tabla protegida: solo lectura; se escribe con los sp_*. */
class SolicitudActitudinal extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Solicitud_actitudinal';

    protected $primaryKey = 'ID_solicitud';

    protected function casts(): array
    {
        return [
            'Puntos' => 'decimal:2',
            'Fecha_incidencia' => 'date',
            'Fecha_solicitud' => 'datetime',
            'Estado_solicitud' => 'integer',
            'Fecha_resolucion' => 'datetime',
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

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoAcad::class, 'ID_periodo', 'ID_periodo');
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaIncidenciaActitudinal::class, 'ID_categoria', 'ID_categoria');
    }
}
