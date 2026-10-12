<?php

namespace App\Filament\Concerns;

use Filament\Schemas\Components\View;

/**
 * Para páginas con una parte lenta (Neo4j, un procedimiento pesado): la
 * página se abre al instante con un esqueleto, y en cuanto aparece pide
 * esa parte con cargar(). Mientras $cargado sea false, la página no debe
 * consultar lo lento.
 */
trait CargaDiferida
{
    public bool $cargado = false;

    public function cargar(): void
    {
        $this->cargado = true;
    }

    /** Esqueleto que se muestra mientras tanto y que dispara cargar(). */
    protected function esqueleto(int $tarjetas = 0, int $filas = 6): View
    {
        return View::make('filament.esqueletos.bloques')
            ->viewData(['tarjetas' => $tarjetas, 'filas' => $filas, 'cargar' => true]);
    }
}
