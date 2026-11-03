<?php

namespace App\Filament\Concerns;

use Filament\Schemas\Components\View;

/**
 * Para páginas con una parte lenta (Neo4j, un procedimiento pesado): la
 * página se abre al instante con un indicador de carga, y en cuanto aparece pide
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

    /** Indicador de carga que se muestra mientras tanto y que dispara cargar(). */
    protected function indicadorCarga(?string $texto = null): View
    {
        return View::make('filament.carga.indicador')
            ->viewData(['cargar' => true, 'texto' => $texto]);
    }
}
