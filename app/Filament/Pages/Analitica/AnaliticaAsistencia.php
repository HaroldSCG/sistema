<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;

/** Analítica > Asistencia: asistencia_metricas por grupo y periodo. */
class AnaliticaAsistencia extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Asistencia';

    protected static ?string $title = 'Analítica de asistencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'analitica/asistencia';

    protected function bloques(): array
    {
        return [
            new Bloque('asistencia', 'Asistencia por grupo y periodo',
                'Solo días lectivos ya terminados. % registrado: registros sobre los esperados; lo que falta es un día sin pasar lista ni cerrar.',
                'asistencia_metricas', [
                    'grupoNombre' => ['Grupo'],
                    'periodo' => ['Periodo', 'periodo'],
                    'diasAcademicos' => ['Días'],
                    'estudiantesActivos' => ['Estudiantes'],
                    'presentes' => ['Presentes'],
                    'tardanzas' => ['Tardes'],
                    'ausencias' => ['Ausencias'],
                    'presentesPorJustificacion' => ['Por justificación'],
                    'pctAsistencia' => ['% asistencia', 'pct'],
                    'pctPuntualidad' => ['% puntualidad', 'pct'],
                    'pctCobertura' => ['% registrado', 'pct'],
                ]),
        ];
    }
}
