<?php

namespace App\Support;

use Filament\Facades\Filament;

/**
 * Ajustes del servidor que hacen que cada página tarde segundos aunque las
 * consultas sean rápidas. Se revisan desde la petición web (OPcache y
 * Xdebug se configuran aparte para la consola y para el servidor web).
 */
final class RendimientoServidor
{
    /** @return list<array{Ajuste: string, Estado: string, Bien: bool, Como: string}> */
    public static function revisiones(): array
    {
        $opcache = function_exists('opcache_get_status') && (bool) (@opcache_get_status(false)['opcache_enabled'] ?? false);
        $cacheLaravel = app()->configurationIsCached() && app()->routesAreCached();
        $cacheFilament = (bool) Filament::getCurrentPanel()?->hasCachedComponents()
            && is_file(app()->bootstrapPath('cache/blade-icons.php'));
        $localhost = PHP_OS_FAMILY === 'Windows' && config('database.connections.mysql.host') === 'localhost';

        return [
            [
                'Ajuste' => 'OPcache',
                'Bien' => $opcache,
                'Estado' => $opcache ? 'Activo' : 'Apagado',
                'Como' => 'En php.ini: zend_extension=opcache y opcache.enable=1; reinicie el servidor web. Sin OPcache cada página vuelve a compilar miles de archivos de PHP.',
            ],
            [
                'Ajuste' => 'Xdebug',
                'Bien' => ! extension_loaded('xdebug'),
                'Estado' => extension_loaded('xdebug') ? 'Cargado' : 'No cargado',
                'Como' => 'Quítelo de php.ini (o xdebug.mode=off) cuando no esté depurando: vuelve varias veces más lenta cada petición.',
            ],
            [
                'Ajuste' => 'Cachés de Laravel y Filament',
                'Bien' => $cacheLaravel && $cacheFilament,
                'Estado' => $cacheLaravel && $cacheFilament ? 'Generadas' : 'Sin generar',
                'Como' => 'Ejecute composer optimizar en el servidor, y otra vez después de cambiar .env o actualizar el código.',
            ],
            ...($localhost ? [[
                'Ajuste' => 'Conexión a MySQL',
                'Bien' => false,
                'Estado' => 'DB_HOST=localhost',
                'Como' => 'Use DB_HOST=127.0.0.1 en .env: en Windows, localhost intenta primero IPv6 y cada conexión espera antes de caer a IPv4.',
            ]] : []),
        ];
    }
}
