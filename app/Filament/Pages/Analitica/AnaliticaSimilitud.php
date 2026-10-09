<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;

/** Analítica > Similitud: secciones con perfiles parecidos y estudiantes parecidos a uno elegido. */
class AnaliticaSimilitud extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Similitud';

    protected static ?string $title = 'Similitud';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-square-2-stack';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'analitica/similitud';

    protected static bool $agrupa = false;

    protected function bloques(): array
    {
        return [
            new Bloque('secciones', 'Secciones parecidas',
                'Pares de secciones con asistencia, tardanzas e incidencias casi iguales (similitud de 0.95 o más, sobre 1).',
                'patron_secciones_similares', [
                    'seccionA' => ['Sección'],
                    'seccionB' => ['Se parece a'],
                    'similitud' => ['Similitud', 'num'],
                ], vacio: 'No hay secciones con perfiles casi iguales.'),
            new Bloque('estudiantes', 'Estudiantes parecidos al elegido',
                'Los 10 estudiantes más parecidos en asistencia, tardanzas, incidencias y punteo.',
                'patron_estudiantes_similares', [
                    'estudiante' => ['Estudiante'],
                    'codigoPersonal' => ['Código'],
                    'grupo' => ['Grupo'],
                    'similitud' => ['Similitud', 'num'],
                ], vacio: 'Elija un estudiante en los filtros para ver los más parecidos a él.'),
        ];
    }
}
