<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Réplica analítica en Neo4j (meta 10): incremental cada 5 minutos y
// completa de madrugada. Sin NEO4J_CLAVE no corre.
Schedule::command('neo4j:sincronizar')->everyFiveMinutes()->withoutOverlapping()
    ->skip(fn () => blank(config('services.neo4j.clave')));
Schedule::command('neo4j:sincronizar --completo')->dailyAt('02:30')->withoutOverlapping()
    ->skip(fn () => blank(config('services.neo4j.clave')));
