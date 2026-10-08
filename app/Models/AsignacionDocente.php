<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Asignacion_docente — Tabla protegida: solo lectura; se escribe con los sp_*. */
class AsignacionDocente extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Asignacion_docente';

    protected $primaryKey = 'ID_asignacion';

    protected function casts(): array
    {
        return [
            'Fecha_inicio' => 'date',
            'Fecha_fin' => 'date',
            'Estado' => 'integer',
        ];
    }

    public function seccion(): BelongsTo
    {
        return $this->belongsTo(GradoSeccion::class, 'ID_gradoseccion', 'ID_gradoseccion');
    }

    public function docente(): BelongsTo
    {
        return $this->belongsTo(DocenteGuia::class, 'ID_docente', 'ID_docente');
    }
}
