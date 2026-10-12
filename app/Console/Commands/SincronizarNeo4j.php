<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SincronizacionNeo4jService;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan neo4j:sincronizar              Incremental (cada 5 minutos)
 * php artisan neo4j:sincronizar --completo   Recarga y reconciliación (diaria)
 * php artisan neo4j:sincronizar --desde-cero Vacía Neo4j y carga todo (si MySQL se recargó)
 *
 * La programación está en routes/console.php y la conexión en
 * config/services.php (NEO4J_* en .env). Lo mismo se ejecuta desde
 * Administración > Sincronización Neo4j.
 */
class SincronizarNeo4j extends Command
{
    protected $signature = 'neo4j:sincronizar
                            {--completo : Recarga todo, recalcula todos los calendarios y reconcilia eliminaciones}
                            {--desde-cero : Vacía Neo4j y hace la carga completa}';

    protected $description = 'Copia la base MySQL asistencia_qr hacia Neo4j (réplica analítica)';

    public function handle(SincronizacionNeo4jService $servicio): int
    {
        try {
            $resultado = $servicio->ejecutar(
                (bool) $this->option('completo'),
                'Comando',
                fn (string $mensaje) => $this->line($mensaje),
                (bool) $this->option('desde-cero'),
            );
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
        $this->info('Neo4j: '.json_encode($resultado['resumen'] ?? [], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
