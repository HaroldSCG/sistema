<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\DatosPruebaSeeder;
use Faker\Factory;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan datos:prueba
 * php artisan datos:prueba --alumnos=30 --semilla=7 --clave=otraClave
 *
 * Carga datos de demostración en una base recién creada (ver
 * Database\Seeders\DatosPruebaSeeder). Equivale a
 * php artisan db:seed --class=DatosPruebaSeeder, pero con opciones.
 */
class GenerarDatosPrueba extends Command
{
    protected $signature = 'datos:prueba
        {--alumnos=22 : Estudiantes promedio por sección}
        {--sin-inscribir=15 : Estudiantes activos sin sección, para probar la inscripción masiva}
        {--semilla=2026 : Semilla del azar; la misma semilla genera los mismos datos (0 = al azar)}
        {--clave=demo1234 : Contraseña de las cuentas de prueba}
        {--fin-ciclo=11-27 : Mes-día en que termina el 4.º bimestre}
        {--force : Ejecutar aunque APP_ENV sea production}';

    protected $description = 'Genera datos de prueba (estudiantes, secciones, asistencia, justificaciones e incidencias) para demostrar el sistema';

    public function handle(): int
    {
        if (! class_exists(Factory::class)) {
            $this->error('Falta fakerphp/faker. Instale las dependencias de desarrollo: composer install (sin --no-dev).');

            return self::FAILURE;
        }

        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('APP_ENV es production. Los datos de prueba no se pueden borrar después; use --force si de verdad quiere cargarlos.');

            return self::FAILURE;
        }

        if (! preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', (string) $this->option('fin-ciclo'))) {
            $this->error('--fin-ciclo debe tener el formato MM-DD, por ejemplo 10-16.');

            return self::FAILURE;
        }

        $seeder = new DatosPruebaSeeder;
        $seeder->setContainer($this->laravel)->setCommand($this);
        $seeder->alumnosPorSeccion = max(5, (int) $this->option('alumnos'));
        $seeder->sinInscribir = max(0, (int) $this->option('sin-inscribir'));
        $seeder->semilla = ((int) $this->option('semilla')) ?: null;
        $seeder->clave = (string) $this->option('clave');
        $seeder->finCiclo = (string) $this->option('fin-ciclo');

        $inicio = microtime(true);

        try {
            $seeder->__invoke();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Listo en %.0f s.', microtime(true) - $inicio));

        return self::SUCCESS;
    }
}
