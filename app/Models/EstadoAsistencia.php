<?php

namespace App\Models;

use App\Models\Concerns\SoloLectura;

/** Estado_asistencia — Tabla protegida: solo lectura; se escribe con los sp_*. */
class EstadoAsistencia extends ModeloBd
{
    use SoloLectura;

    protected $table = 'Estado_asistencia';

    protected $primaryKey = 'ID_estado';

    public $incrementing = false;
}
