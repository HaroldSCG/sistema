<?php

namespace App\Models;

use App\Enums\TipoBitacora;
use Illuminate\Database\Eloquent\Model;

/** Una fila de Administración > Bitácora. Solo lectura: la escribe App\Support\Bitacora. */
class MovimientoBitacora extends Model
{
    protected $table = 'bitacora';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fecha' => 'datetime',
            'datos' => 'array',
        ];
    }

    public function tipoBitacora(): ?TipoBitacora
    {
        return TipoBitacora::tryFrom((string) $this->tipo);
    }
}
