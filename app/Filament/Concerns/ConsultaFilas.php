<?php

namespace App\Filament\Concerns;

use Illuminate\Support\Facades\DB;

/** Filas de una consulta como arreglos, para RepeatableEntry. */
trait ConsultaFilas
{
    /**
     * @param  array<int, mixed>  $parametros
     * @return list<array<string, mixed>>
     */
    protected function filas(string $sql, array $parametros): array
    {
        return array_map(fn ($fila) => (array) $fila, DB::select($sql, $parametros));
    }
}
