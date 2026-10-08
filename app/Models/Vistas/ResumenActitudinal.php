<?php

namespace App\Models\Vistas;

class ResumenActitudinal extends Vista
{
    protected $table = 'v_resumen_actitudinal';

    protected $primaryKey = 'ID_actitudinal';

    protected function casts(): array
    {
        return [
            'Punteo_final' => 'decimal:2',
        ];
    }
}
