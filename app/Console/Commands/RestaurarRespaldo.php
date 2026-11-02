<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * php artisan respaldo:restaurar respaldo_2026-11-02_020000.zip
 *
 * Borra la base MySQL y la vuelve a crear con la del respaldo, y copia los
 * archivos encima de los actuales. Antes crea un respaldo del estado actual
 * (antes-de-restaurar). Solo existe en la consola, a propósito: desde la web
 * se podría disparar por error.
 *
 *   --usuario=root     usuario de MySQL con permiso para borrar y crear la
 *                      base (pide la contraseña); por defecto, el de la app
 *   --solo-base        no copia los archivos
 *   --con-env          también restaura el .env (guarda el actual en .env.antes-de-restaurar)
 *   --sin-copia        no crea el respaldo previo
 */
class RestaurarRespaldo extends Command
{
    protected $signature = 'respaldo:restaurar
                            {archivo? : Nombre del .zip en la carpeta de respaldos (sin él, se elige de la lista)}
                            {--usuario= : Usuario de MySQL con permiso para borrar y crear la base}
                            {--solo-base : Restaura solo la base de datos}
                            {--con-env : También restaura el archivo .env}
                            {--sin-copia : No crea antes un respaldo del estado actual}
                            {--force : No pide confirmación}';

    protected $description = 'Restaura un respaldo: base MySQL, archivos y, si se pide, el .env';

    public function handle(RespaldoService $respaldos): int
    {
        $nombre = $this->argument('archivo');
        if (! $nombre) {
            $lista = array_column($respaldos->lista(), 'nombre');
            if ($lista === []) {
                $this->error('No hay respaldos en '.$respaldos->carpeta().'.');

                return self::FAILURE;
            }
            $nombre = $this->choice('¿Qué respaldo restaurar?', $lista, 0);
        }

        $nombre = basename((string) $nombre);

        try {
            $manifiesto = $respaldos->manifiesto($nombre);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $base = config('database.connections.mysql.database');
        $this->warn("Se borrará la base «{$base}» y se reemplazará por la del respaldo del {$manifiesto['fecha']} ({$manifiesto['origen']}).");
        if (! $this->option('solo-base')) {
            $this->warn('Los archivos de '.implode(', ', $manifiesto['carpetas'] ?? []).' se sobrescribirán con los del respaldo.');
        }

        if (! $this->option('force') && ! $this->confirm('¿Continuar?')) {
            $this->line('Cancelado.');

            return self::SUCCESS;
        }

        $usuario = $this->option('usuario') ?: null;
        $clave = $usuario !== null ? (string) $this->secret("Contraseña de MySQL de {$usuario}") : null;

        try {
            if (! $this->option('sin-copia')) {
                $previo = $respaldos->crear('Comando', 'antes-de-restaurar', fn (string $m) => $this->line($m));
                $this->info("Estado actual guardado en {$previo['nombre']}.");
            }

            $resultado = $respaldos->restaurar(
                $nombre,
                $usuario,
                $clave,
                conArchivos: ! $this->option('solo-base'),
                conEnv: (bool) $this->option('con-env'),
                log: fn (string $m) => $this->line($m),
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        Artisan::call('optimize:clear');

        $this->info("Base «{$resultado['base']}» restaurada; {$resultado['archivos']} archivos copiados".($resultado['env'] ? ' y .env restaurado.' : '.'));
        $this->line('Neo4j quedó con los datos anteriores. Reconstrúyalo con: php artisan neo4j:sincronizar --desde-cero');

        return self::SUCCESS;
    }
}
