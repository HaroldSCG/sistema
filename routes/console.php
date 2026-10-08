<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Console\Scheduling\Schedule;

Artisan::command('inspire', function () {
    
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Schedule::command('neo4j:sincronizar')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('neo4j:sincronizar --completo')->dailyAt('02:30')->withoutOverlapping();