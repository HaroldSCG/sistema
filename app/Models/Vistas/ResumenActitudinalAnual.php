<?php

namespace App\Models\Vistas;

class ResumenActitudinalAnual extends Vista
{
    protected $table = 'v_resumen_actitudinal_anual';

    /**
     * Vista agregada por estudiante y año: ID_estudiante identifica la fila
     * solo dentro de un año, así que toda consulta debe filtrar por Anio.
     */
    protected $primaryKey = 'ID_estudiante';

    protected function casts(): array
    {
        return [
            'Promedio_punteo' => 'decimal:2',
        ];
    }
}
