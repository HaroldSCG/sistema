<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Respaldos del sistema
    |--------------------------------------------------------------------------
    |
    | Cada respaldo es un .zip con la base MySQL completa (tablas, datos,
    | procedimientos, funciones, triggers, eventos y vistas), los archivos
    | que cargan los usuarios y el .env (con la APP_KEY). Neo4j no se
    | respalda: se reconstruye desde MySQL con
    | php artisan neo4j:sincronizar --desde-cero.
    |
    | Lo crea php artisan respaldo:crear (programado en routes/console.php)
    | o Administración > Respaldos, y lo restaura php artisan
    | respaldo:restaurar, que solo corre en la consola del servidor.
    |
    */

    // Carpeta de los .zip. Mejor en otro disco o en una carpeta sincronizada
    // con la nube: si el disco del servidor falla, el respaldo se pierde con él.
    'ruta' => env('RESPALDOS_RUTA', storage_path('app/respaldos')),

    // Programas de MySQL. En XAMPP, por ejemplo,
    // C:\xampp\mysql\bin\mysqldump.exe y C:\xampp\mysql\bin\mysql.exe.
    'mysqldump' => env('RESPALDOS_MYSQLDUMP', 'mysqldump'),
    'mysql' => env('RESPALDOS_MYSQL', 'mysql'),

    // Respaldos que se conservan; los más antiguos se borran al crear uno nuevo
    // (0 = no borrar nunca).
    'conservar' => (int) env('RESPALDOS_CONSERVAR', 14),

    // Hora del respaldo automático diario (vacío = sin respaldo automático).
    'hora' => env('RESPALDOS_HORA', '02:00'),

    // Carpetas que se copian dentro del .zip: nombre en el .zip => ruta.
    'carpetas' => [
        'designs' => env('PLANTILLAS_RUTA', base_path('designs')),
        'storage/app' => storage_path('app'),
        'public/img/reportes' => public_path('img/reportes'),
    ],

    // Partes de esas carpetas que no se copian (temporales y los mismos respaldos).
    'excluir' => [
        storage_path('app/respaldos'),
        storage_path('app/private/livewire-tmp'),
        storage_path('app/livewire-tmp'),
    ],

    // Segundos que puede tardar mysqldump o mysql.
    'tiempo_maximo' => (int) env('RESPALDOS_TIEMPO_MAXIMO', 1800),

];
