<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** Categoria_incidencia_actitudinal — Catálogo editable con Eloquent. */
class CategoriaIncidenciaActitudinal extends ModeloBd
{
    protected $table = 'Categoria_incidencia_actitudinal';

    protected $primaryKey = 'ID_categoria';

    /** Columnas generadas por MySQL. */
    protected $guarded = ['Tipo_movimiento'];

    protected function casts(): array
    {
        return [
            'Puntos_min' => 'decimal:2',
            'Puntos_max' => 'decimal:2',
            'Estado' => 'integer',
        ];
    }

    public function solicitudes(): HasMany
    {
        return $this->hasMany(SolicitudActitudinal::class, 'ID_categoria', 'ID_categoria');
    }
}
