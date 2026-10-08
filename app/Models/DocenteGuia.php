<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Docente_guia — Solo la escribe App\Services\UsuarioDocenteService. */
class DocenteGuia extends ModeloBd
{
    protected $table = 'Docente_guia';

    protected $primaryKey = 'ID_docente';

    protected function casts(): array
    {
        return [
            'Estado' => 'integer',
            'Fecha_ingreso' => 'date',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ID_usuario', 'id');
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionDocente::class, 'ID_docente', 'ID_docente');
    }
}
