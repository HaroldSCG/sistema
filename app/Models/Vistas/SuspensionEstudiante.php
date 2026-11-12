<?php

namespace App\Models\Vistas;

/** v_suspension_estudiante: suspensiones con estudiante, sección, bimestre, días lectivos y estado de hoy. */
class SuspensionEstudiante extends Vista
{
    protected $table = 'v_suspension_estudiante';

    protected $primaryKey = 'ID_suspension';

    protected function casts(): array
    {
        return [
            'Fecha_inicio' => 'date',
            'Fecha_fin' => 'date',
            'Fecha_fin_original' => 'date',
            'Fecha_registro' => 'datetime',
            'Fecha_levantamiento' => 'datetime',
            'Estado' => 'integer',
            'Dias_lectivos' => 'integer',
            'Levantada' => 'boolean',
        ];
    }
}
