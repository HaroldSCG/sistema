<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;
use App\Services\GraficasService;

/**
 * Analítica > Asistencia: asistencia_metricas por grupo y periodo, con su
 * gráfica y la de ausencias y tardanzas por día de la semana.
 */
class AnaliticaAsistencia extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Asistencia';

    protected static ?string $title = 'Analítica de asistencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'analitica/asistencia';

    protected static bool $conGraficas = true;

    protected function graficas(): array
    {
        $graficas = app(GraficasService::class);
        $bloque = $this->bloques()[0];
        $porGrupo = $graficas->porGrupo($this->crudas($bloque), [
            'pctAsistencia' => ['% asistencia', GraficasService::ESTADOS['Presentes']],
            'pctTardanza' => ['% tardanza', GraficasService::ESTADOS['Tardes']],
            'pctAusencia' => ['% ausencia', GraficasService::ESTADOS['Ausentes']],
        ], $this->agrupaPorPeriodo(), apilar: true);

        return [
            $this->grafica(
                $this->agrupaPorPeriodo() ? '% de asistencia en el tiempo' : 'Asistencia por grupo',
                $this->agrupaPorPeriodo() ? 'Un grupo por línea (los primeros 8).' : 'Presentes, tardes y ausentes en % de los registros esperados (los primeros 12 grupos).',
                $porGrupo['tipo'],
                $porGrupo['datos'],
                $porGrupo['tipo'] === 'bar'
                    ? ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true, 'max' => 100]]]
                    : ['scales' => ['y' => ['suggestedMin' => 50, 'suggestedMax' => 100]]],
            ),
            $this->grafica('Ausencias y tardanzas por día de la semana', 'En % de los registros esperados de cada día.', 'bar',
                $graficas->diaSemana($this->parametros())),
        ];
    }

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
