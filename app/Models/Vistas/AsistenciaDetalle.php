<?php

namespace App\Models\Vistas;

use App\Services\SeccionesService;

class AsistenciaDetalle extends Vista
{
    protected $table = 'v_asistencia_detalle';

    protected $primaryKey = 'ID_asistencia';

    protected function casts(): array
    {
        return [
            'Fecha' => 'date',
            'ID_estado' => 'integer',
        ];
    }

    /** Texto de la sección; no se calcula en la consulta (ver SeccionesService::texto). */
    public function getTextoSeccionAttribute(): ?string
    {
        return $this->ID_gradoseccion ? SeccionesService::texto((int) $this->ID_gradoseccion) : null;
    }
}
