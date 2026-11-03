<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan respaldo:crear          Respaldo de la base, los archivos y el .env
 * php artisan respaldo:crear --lista  Muestra los respaldos guardados
 *
 * Programado todos los días a RESPALDOS_HORA en routes/console.php. La
 * carpeta, los programas de MySQL y cuántos se conservan están en
 * config/respaldos.php (RESPALDOS_* en .env).
 */
class CrearRespaldo extends Command
{
    protected $signature = 'respaldo:crear
                            {--lista : Solo muestra los respaldos guardados}
                            {--programado : Lo ejecuta el programador de tareas}';

    protected $description = 'Crea un respaldo .zip de la base MySQL, los archivos cargados y el .env';

    public function handle(RespaldoService $respaldos): int
    {
        if ($this->option('lista')) {
            $filas = array_map(fn (array $r) => [$r['nombre'], $r['fecha'], RespaldoService::tamanoLegible($r['tamano']), $r['origen'] ?? '—'], $respaldos->lista());
            $filas === []
                ? $this->warn('No hay respaldos en '.$respaldos->carpeta().'.')
                : $this->table(['Archivo', 'Fecha', 'Tamaño', 'Origen'], $filas);

            return self::SUCCESS;
        }

        try {
            $resultado = $respaldos->crear(
                $this->option('programado') ? 'Programado' : 'Comando',
                log: fn (string $mensaje) => $this->line($mensaje),
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Respaldo creado: {$resultado['ruta']} (".RespaldoService::tamanoLegible($resultado['tamano']).", {$resultado['segundos']} s)");
        foreach ($resultado['eliminados'] as $nombre) {
            $this->line("Eliminado por antiguo: {$nombre}");
        }

        return self::SUCCESS;
    }
}
