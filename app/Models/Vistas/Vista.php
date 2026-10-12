<?php

namespace App\Models\Vistas;

use App\Models\Concerns\SoloLectura;
use Illuminate\Database\Eloquent\Model;

/** Modelo de solo lectura sobre una vista v_*. */
abstract class Vista extends Model
{
    use SoloLectura;

    public $timestamps = false;

    public $incrementing = false;
}
