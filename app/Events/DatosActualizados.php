<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Aviso por WebSocket (Reverb) de que cambiaron los datos del panel diario:
 * "mysql" cuando se registró algo en la base (asistencia, incidencias,
 * calendario) y "neo4j" cuando terminó una sincronización. Solo lleva el
 * origen; cada página vuelve a leer lo que muestra.
 */
class DatosActualizados implements ShouldBroadcastNow
{
    use Dispatchable;

    public const CANAL = 'panel-diario';

    public const EVENTO = 'datos.actualizados';

    public function __construct(public readonly string $origen) {}

    public function broadcastOn(): Channel
    {
        return new Channel(self::CANAL);
    }

    public function broadcastAs(): string
    {
        return self::EVENTO;
    }

    /** @return array{origen: string} */
    public function broadcastWith(): array
    {
        return ['origen' => $this->origen];
    }
}
