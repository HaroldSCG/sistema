<?php

namespace App\Models\Vistas;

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
}
