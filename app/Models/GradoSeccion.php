<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Grado_seccion — Catálogo editable con Eloquent. */
class GradoSeccion extends ModeloBd
{
    protected $table = 'Grado_seccion';

    protected $primaryKey = 'ID_gradoseccion';

    /** Columnas generadas por MySQL. */
    protected $guarded = ['ID_carrera_key'];

    protected function casts(): array
    {
        return [
            'Grado' => 'integer',
        ];
    }

    public function ciclo(): BelongsTo
    {
        return $this->belongsTo(CicloEscolar::class, 'Anio', 'Anio');
    }

    public function nivel(): BelongsTo
    {
        return $this->belongsTo(NivelAcademico::class, 'ID_nivel', 'ID_nivel');
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class, 'ID_jornada', 'ID_jornada');
    }

    public function carrera(): BelongsTo
    {
        return $this->belongsTo(Carrera::class, 'ID_carrera', 'ID_carrera');
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionDocente::class, 'ID_gradoseccion', 'ID_gradoseccion');
    }

    public function historial(): HasMany
    {
        return $this->hasMany(HistorialEstudiante::class, 'ID_gradoseccion', 'ID_gradoseccion');
    }
}
