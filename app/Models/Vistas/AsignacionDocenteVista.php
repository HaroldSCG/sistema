<?php

namespace App\Models\Vistas;

class AsignacionDocenteVista extends Vista
{
    protected $table = 'v_asignacion_docente';

    protected $primaryKey = 'ID_asignacion';

    protected function casts(): array
    {
        return [
            'Fecha_inicio' => 'date',
            'Fecha_fin' => 'date',
            'Fecha_fin_efectiva' => 'date',
            'ID_estado_actual' => 'integer',
        ];
    }
}
