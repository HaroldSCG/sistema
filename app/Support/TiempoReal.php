<?php

namespace App\Support;

use App\Events\DatosActualizados;
use App\Jobs\SincronizarNeo4jTiempoReal;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Actualización en tiempo real del panel diario y de las gráficas.
 *
 * Cada escritura en MySQL avisa por WebSocket (Laravel Reverb) a las
 * páginas abiertas y pide una sincronización incremental de Neo4j; al
 * terminar la sincronización llega un segundo aviso y las gráficas de Neo4j
 * se vuelven a leer. Los avisos de una misma petición se juntan en uno y se
 * envían al terminar la respuesta (en consola, en el momento). Si Reverb no está configurado, las
 * páginas consultan cada minuto.
 */
class TiempoReal
{
    /** Cambia con cada sincronización: invalida las gráficas guardadas en caché. */
    private const VERSION_NEO4J = 'tiempo_real.version_neo4j';

    /** @var array<string, true> */
    private static array $pendientes = [];

    /** Reverb configurado: las páginas escuchan el canal en lugar de consultar. */
    public static function activo(): bool
    {
        return config('broadcasting.default') === 'reverb'
            && filled(config('broadcasting.connections.reverb.key'));
    }

    /** Escuchas de Livewire para el canal del panel ([] sin Reverb). */
    public static function escuchas(string $metodo): array
    {
        return self::activo()
            ? ['echo:'.DatosActualizados::CANAL.',.'.DatosActualizados::EVENTO => $metodo]
            : [];
    }

    /** Se registró algo en MySQL. */
    public static function cambioEnMysql(): void
    {
        self::avisar('mysql');

        if (filled(config('services.neo4j.clave')) && config('queue.default') !== 'sync') {
            try {
                SincronizarNeo4jTiempoReal::dispatch()->delay(now()->addSeconds(5));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Terminó una sincronización de Neo4j. */
    public static function neo4jSincronizado(): void
    {
        Cache::forever(self::VERSION_NEO4J, (string) microtime(true));
        self::avisar('neo4j');
    }

    public static function versionNeo4j(): string
    {
        return (string) Cache::get(self::VERSION_NEO4J, '0');
    }

    private static function avisar(string $origen): void
    {
        if (! self::activo() || isset(self::$pendientes[$origen])) {
            return;
        }

        // En consola (tarea programada, cola) no hay respuesta que esperar.
        if (app()->runningInConsole()) {
            self::$pendientes[$origen] = true;
            self::enviar();

            return;
        }

        if (self::$pendientes === []) {
            app()->terminating(fn () => self::enviar());
        }

        self::$pendientes[$origen] = true;
    }

    /** Envía los avisos pendientes; si Reverb no responde, la escritura no falla por eso. */
    public static function enviar(): void
    {
        $origenes = array_keys(self::$pendientes);
        self::$pendientes = [];

        foreach ($origenes as $origen) {
            try {
                event(new DatosActualizados($origen));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
