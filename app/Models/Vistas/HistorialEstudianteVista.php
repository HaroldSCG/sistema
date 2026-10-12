<?php

namespace App\Models\Vistas;

class HistorialEstudianteVista extends Vista
{
    protected $table = 'v_historial_estudiante';

    protected $primaryKey = 'ID_historial';

    protected function casts(): array
    {
        return [
            'Fecha_inicio' => 'date',
            'Fecha_fin' => 'date',
            'Fecha_fin_efectiva' => 'date',
        ];
    }
}
