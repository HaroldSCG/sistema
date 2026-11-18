<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * php artisan bd:actualizar
 *
 * Actualiza una base ya instalada con los scripts de database/bd/mysql, sin
 * borrar datos: corre el script 9 (lo que falte de suspensiones y permisos)
 * y vuelve a crear procedimientos, triggers, eventos y vistas (6, 7, 7.4 y
 * 7.5). Si la base ya tiene las vistas de Neo4j, también las actualiza.
 * La base, el servidor y el usuario salen del .env (DB_*), así que sirve
 * aunque la base no se llame asistencia_qr.
 *
 *   --usuario=root   usuario de MySQL con permiso para crear rutinas, triggers
 *                    y eventos (pide la contraseña); por defecto, el de la app
 *   --force          no pide confirmación
 */
class ActualizarBaseDatos extends Command
{
    /** Scripts en el orden en que se ejecutan, relativos a database/bd. */
    public const SCRIPTS = [
        'mysql/9_actualizacion_suspensiones.sql',
        'mysql/6_procedures_funciones.sql',
        'mysql/7_triggers.sql',
        'mysql/7.4_eventos.sql',
        'mysql/7.5_vistas.sql',
    ];

    public const SCRIPT_NEO4J = 'neo4j/database/mysql/mysql_exportacion_neo4j.sql';

    protected $signature = 'bd:actualizar
                            {--usuario= : Usuario de MySQL con permiso para crear rutinas, triggers y eventos}
                            {--force : No pide confirmación}';

    protected $description = 'Actualiza la base del .env con los scripts de database/bd/mysql, sin borrar datos';

    public function handle(RespaldoService $respaldos): int
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->error('Solo aplica a MySQL.');

            return self::FAILURE;
        }

        $base = (string) config('database.connections.mysql.database');
        $usuario = $this->option('usuario') ?: null;
        $clave = $usuario !== null ? (string) $this->secret("Contraseña de MySQL para {$usuario}") : null;

        $scripts = self::SCRIPTS;
        $conNeo4j = DB::table('information_schema.VIEWS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'like', 'v\_neo4j\_%')
            ->exists();
        if ($conNeo4j) {
            $scripts[] = self::SCRIPT_NEO4J;
        }

        $this->line("Base: {$base} en ".config('database.connections.mysql.host'));
        $this->line('Scripts: '.implode(', ', array_map('basename', $scripts)));

        if (! $this->option('force') && ! $this->confirm('Se recomienda tener la app en mantenimiento (php artisan down). ¿Continuar?', true)) {
            return self::FAILURE;
        }

        foreach ($scripts as $script) {
            try {
                $this->components->task(basename($script), fn () => $respaldos->ejecutarScript(database_path('bd/'.$script), $usuario, $clave));
            } catch (Throwable $e) {
                $this->error("Falló en {$script}: ".$e->getMessage());

                return self::FAILURE;
            }
        }

        try {
            Artisan::call('optimize:clear');
        } catch (Throwable) {
            // Las cachés no impiden que la base quede actualizada.
        }

        $this->info('Base actualizada.');
        if ($conNeo4j) {
            $this->line('Con Neo4j, falta: php artisan neo4j:sincronizar --completo');
        }

        return self::SUCCESS;
    }
}
