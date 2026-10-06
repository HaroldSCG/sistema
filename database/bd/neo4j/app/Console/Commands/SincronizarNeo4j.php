<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Neo4j\Neo4jHttp;
use App\Neo4j\SincronizadorNeo4j;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * php artisan neo4j:sincronizar              Incremental (cada 5 minutos)
 * php artisan neo4j:sincronizar --completo   Recarga y reconciliación (diaria)
 *
 * Configuración en config/services.php:
 *   'neo4j' => [
 *       'url'     => env('NEO4J_URL', 'http://localhost:7474'),
 *       'usuario' => env('NEO4J_USUARIO', 'neo4j'),
 *       'clave'   => env('NEO4J_CLAVE'),
 *       'base'    => env('NEO4J_BASE', 'neo4j'),
 *   ],
 *
 * Programación en routes/console.php (Laravel 11+):
 *   Schedule::command('neo4j:sincronizar')->everyFiveMinutes()->withoutOverlapping();
 *   Schedule::command('neo4j:sincronizar --completo')->dailyAt('02:30')->withoutOverlapping();
 */
class SincronizarNeo4j extends Command
{
    protected $signature = 'neo4j:sincronizar
                            {--completo : Recarga todo, recalcula todos los calendarios y reconcilia eliminaciones}';

    protected $description = 'Copia la base MySQL asistencia_qr hacia Neo4j (réplica analítica)';

    public function handle(): int
    {
        $neo4j = new Neo4jHttp(
            (string) config('services.neo4j.url', 'http://localhost:7474'),
            (string) config('services.neo4j.usuario', 'neo4j'),
            (string) config('services.neo4j.clave'),
            (string) config('services.neo4j.base', 'neo4j'),
        );

        $sincronizador = new SincronizadorNeo4j(
            DB::connection()->getPdo(),
            $neo4j,
            base_path('database/neo4j/neo4j_sincronizacion.cypher'),
            log: fn (string $mensaje) => $this->line($mensaje),
        );

        try {
            $resultado = $sincronizador->sincronizar((bool) $this->option('completo'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (isset($resultado['omitido'])) {
            $this->warn($resultado['omitido']);

            return self::SUCCESS;
        }

        foreach ($resultado['reconciliacion'] ?? [] as $sentencia => $datos) {
            if ((int) ($datos['eliminados'] ?? 0) > 0 || (int) ($datos['conservados'] ?? 0) > 0) {
                $this->line(sprintf('%s: %d eliminados, %d conservados con historia',
                    $sentencia, (int) ($datos['eliminados'] ?? 0), (int) ($datos['conservados'] ?? 0)));
            }
        }
        $this->info('Neo4j: ' . json_encode($resultado['resumen'] ?? [], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
