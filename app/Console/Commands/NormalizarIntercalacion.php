<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\IntercalacionBd;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan bd:intercalacion            Revisa y corrige
 * php artisan bd:intercalacion --revisar  Solo muestra lo que tiene otra intercalación
 *
 * Lo mismo hace la migración normalizar_intercalacion, que corre una sola
 * vez: este comando sirve si después se vuelven a cargar procedimientos o
 * triggers en una base con otra intercalación. Ver App\Support\IntercalacionBd.
 */
class NormalizarIntercalacion extends Command
{
    protected $signature = 'bd:intercalacion {--revisar : Solo lista lo que tiene otra intercalación}';

    protected $description = 'Deja la base, sus tablas, procedimientos, triggers, eventos y vistas en utf8mb4_unicode_ci';

    public function handle(IntercalacionBd $intercalacion): int
    {
        if (! $intercalacion->aplica()) {
            $this->warn('Solo aplica a MySQL.');

            return self::SUCCESS;
        }

        $diferencias = $intercalacion->diferencias();

        if ($intercalacion->enOrden()) {
            $this->info('Todo está en '.IntercalacionBd::INTERCALACION.'.');

            return self::SUCCESS;
        }

        if ($diferencias['base'] !== null) {
            $this->line("Base: {$diferencias['base']}");
        }
        foreach (['tablas', 'rutinas', 'triggers', 'eventos', 'vistas'] as $tipo) {
            if ($diferencias[$tipo] !== []) {
                $this->line(ucfirst($tipo).' ('.count($diferencias[$tipo]).'): '.implode(', ', $diferencias[$tipo]));
            }
        }

        if ($this->option('revisar')) {
            return self::FAILURE;
        }

        try {
            $hechos = array_filter($intercalacion->normalizar());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Corregido: '.collect($hechos)->map(fn ($n, $tipo) => "{$tipo} {$n}")->implode(', ').'.');

        return self::SUCCESS;
    }
}
