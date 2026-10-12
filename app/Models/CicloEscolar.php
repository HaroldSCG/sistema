<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Ciclo_escolar — Tabla protegida: solo lectura; se escribe con los sp_*. */
class CicloEscolar extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Ciclo_escolar';

    protected $primaryKey = 'Anio';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'Fecha_creacion' => 'datetime',
        ];
    }

    public function periodos(): HasMany
    {
        return $this->hasMany(PeriodoAcad::class, 'Anio', 'Anio');
    }

    public function secciones(): HasMany
    {
        return $this->hasMany(GradoSeccion::class, 'Anio', 'Anio');
    }
}
