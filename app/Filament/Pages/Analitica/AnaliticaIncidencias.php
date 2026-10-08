<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;
use Filament\Forms\Components\Select;

/** Analítica > Incidencias: conteos, variación, distribución y días sin incidencias. */
class AnaliticaIncidencias extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Incidencias';

    protected static ?string $title = 'Analítica de incidencias';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'analitica/incidencias';

    protected function filtrosExtra(): array
    {
        return [
            Select::make('movimiento')->label('Tipo')
                ->options(['RESTA' => 'Solo las que restan', 'SUMA' => 'Solo reconocimientos'])
                ->placeholder('Todas')
                ->live(),
        ];
    }

    protected function bloques(): array
    {
        return [
            new Bloque('incidencias', 'Incidencias aprobadas por grupo y periodo',
                '% afectados: estudiantes con al menos una incidencia; reincidencia: de esos, los que tienen más de una.',
                'incidencias_metricas', [
                    'grupoNombre' => ['Grupo'],
                    'periodo' => ['Periodo', 'periodo'],
                    'totalIncidencias' => ['Incidencias'],
                    'graves' => ['Graves'],
                    'moderadas' => ['Moderadas'],
                    'menores' => ['Menores'],
                    'reconocimientos' => ['Reconocimientos'],
                    'afectados' => ['Afectados'],
                    'tasaAfectados' => ['% afectados', 'pct'],
                    'pctReincidencia' => ['% reincidencia', 'pct'],
                    'incidenciasPor100' => ['Por cada 100'],
                ]),
            new Bloque('variacion', 'Comparación con el periodo anterior',
                'El periodo elegido contra el anterior de la misma duración.',
                'incidencias_variacion', [
                    'grupoNombre' => ['Grupo'],
                    'incidencias' => ['Incidencias'],
                    'incidenciasAnterior' => ['Antes'],
                    'variacionAbsoluta' => ['Cambio'],
                    'variacionPorcentual' => ['Cambio %', 'pct'],
                    'puntos' => ['Puntos', 'num'],
                    'puntosAnterior' => ['Puntos antes', 'num'],
                    'estudiantesAfectados' => ['Afectados'],
                    'estudiantesAfectadosAnterior' => ['Afectados antes'],
                ]),
            new Bloque('distribucion', 'Estudiantes según cuántas incidencias tienen', null,
                'distribucion_estudiantes_incidencias', [
                    'grupoNombre' => ['Grupo'],
                    'cantidadIncidencias' => ['Incidencias'],
                    'estudiantes' => ['Estudiantes'],
                    'porcentaje' => ['% del grupo', 'pct'],
                ]),
            new Bloque('dias', 'Días sin incidencias', 'Días lectivos desde la última incidencia aprobada.',
                'dias_sin_incidencias', [
                    'grupoNombre' => ['Grupo'],
                    'estudiantes' => ['Estudiantes'],
                    'estudiantesConIncidencias' => ['Con incidencias'],
                    'ultimaIncidencia' => ['Última incidencia', 'fecha'],
                    'diasSinIncidenciasGrupo' => ['Días sin incidencias'],
                    'promedioDiasSinIncidenciasPorEstudiante' => ['Promedio por estudiante', 'num'],
                    'minimoDiasSinIncidencias' => ['Mínimo'],
                ]),
        ];
    }
}
