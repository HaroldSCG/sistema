<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Fase 8 (pendiente): al instalar el sincronizador de database/bd/neo4j,
// programar aquí neo4j:sincronizar con Illuminate\Support\Facades\Schedule.
