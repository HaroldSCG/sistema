<?php

namespace App\Jobs;

use App\Services\SincronizacionNeo4jService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sincronización incremental pedida por un cambio en MySQL, para que las
 * gráficas de Neo4j se pongan al día sin esperar la tarea programada. Se
 * encola con unos segundos de espera y una sola a la vez: los registros
 * que llegan mientras espera (una fila de escaneos QR) viajan juntos.
 */
class SincronizarNeo4jTiempoReal implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public function handle(SincronizacionNeo4jService $servicio): void
    {
        $resultado = $servicio->ejecutar(false, 'Tiempo real');

        // Otra sincronización estaba corriendo: puede no haber visto el último cambio.
        if (isset($resultado['omitido'])) {
            $this->release(15);
        }
    }
}
