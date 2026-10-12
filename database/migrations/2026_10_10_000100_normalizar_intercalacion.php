<?php

use App\Support\IntercalacionBd;
use Illuminate\Database\Migrations\Migration;

// Repara las bases creadas con otra intercalación (por ejemplo la que MySQL 8
// usa por defecto): la base, sus tablas, procedimientos, funciones, triggers,
// eventos y vistas quedan en utf8mb4_unicode_ci. En una base cargada con los
// scripts actuales no cambia nada. Ver App\Support\IntercalacionBd.
return new class extends Migration
{
    public function up(): void
    {
        $intercalacion = app(IntercalacionBd::class);

        if (! $intercalacion->aplica()) {
            return;
        }

        $hechos = array_filter($intercalacion->normalizar());

        if ($hechos !== [] && app()->runningInConsole() && ! app()->runningUnitTests()) {
            echo '  Intercalación normalizada a '.IntercalacionBd::INTERCALACION.': '
                .collect($hechos)->map(fn ($n, $tipo) => "{$tipo} {$n}")->implode(', ').PHP_EOL;
        }
    }

    public function down(): void
    {
        // No se vuelve a una intercalación que no se puede comparar con las tablas.
    }
};
