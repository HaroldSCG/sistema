<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Historial_estudiante — Tabla protegida: solo lectura; se escribe con los sp_*. */
class HistorialEstudiante extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Historial_estudiante';

    protected $primaryKey = 'ID_historial';

    protected function casts(): array
    {
        return [
            'Fecha_inicio' => 'date',
            'Fecha_fin' => 'date',
        ];
    }

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(Estudiante::class, 'ID_estudiante', 'ID_estudiante');
    }

    public function seccion(): BelongsTo
    {
        return $this->belongsTo(GradoSeccion::class, 'ID_gradoseccion', 'ID_gradoseccion');
    }
}
