<?php

namespace App\Models\Vistas;

class MetricasAsistenciaSeccion extends Vista
{
    protected $table = 'v_metricas_asistencia_seccion';

    /** Vista agregada: no tiene una columna que identifique la fila. */
    protected $primaryKey = null;

    protected function casts(): array
    {
        return [
            'Porcentaje_asistencia' => 'decimal:2',
            'Porcentaje_tardanza' => 'decimal:2',
        ];
    }
}
