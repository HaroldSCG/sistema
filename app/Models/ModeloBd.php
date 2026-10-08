<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Base de los modelos sobre las tablas en español del script SQL. Las
 * columnas Fecha_creacion y Fecha_actualizacion las llena MySQL con sus
 * DEFAULT, así que Eloquent no maneja timestamps.
 */
abstract class ModeloBd extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
