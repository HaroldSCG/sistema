<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;
use App\Services\GraficasService;

/**
 * Analítica > Asistencia, en dos pestañas:
 * - Asistencia: asistencia_metricas por grupo y periodo, con su gráfica y la
 *   de ausencias y tardanzas por día de la semana.
 * - Registros faltantes (antes Calidad de datos): días con registros
 *   faltantes, posibles fallas de captura y días sin cierre.
 */
class AnaliticaAsistencia extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Asistencia';

    protected static ?string $title = 'Analítica de asistencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'analitica/asistencia';

    protected function pestanas(): array
    {
        return [
            'asistencia' => ['Asistencia', 'Presentes, tardanzas y ausencias de cada grupo, y en qué días de la semana se falta más.'],
            'faltantes' => ['Registros faltantes', 'Días en que no se pasó lista completa, secciones sin ningún registro y días que no se cerraron.'],
        ];
    }

    protected function agrupa(): bool
    {
        return $this->pestana !== 'faltantes';
    }

    protected function conGraficas(): bool
    {
        return $this->pestana !== 'faltantes';
    }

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
        return $this->pestana === 'faltantes' ? $this->bloquesFaltantes() : [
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

    /** @return list<Bloque> */
    private function bloquesFaltantes(): array
    {
        return [
            new Bloque('cobertura', 'Días con registros faltantes', 'Secciones y días lectivos terminados en que faltan registros de asistencia, los más recientes primero.',
                'calidad_cobertura', [
                    'fecha' => ['Fecha', 'fecha'],
                    'jornada' => ['Jornada'],
                    'seccion' => ['Sección'],
                    'registrosEsperados' => ['Esperados'],
                    'registrosRealizados' => ['Registrados'],
                    'faltantes' => ['Faltan'],
                    'pctCobertura' => ['% registrado', 'pct'],
                    'cierreEjecutado' => ['Día cerrado', 'si_no'],
                ], vacio: 'Todos los días terminados tienen su registro completo.', limite: 50, invertir: true),
            new Bloque('sin_capturas', 'Posibles fallas de captura', 'Secciones sin ningún registro en un día en que su jornada sí registró a otras, los más recientes primero.',
                'calidad_sin_capturas', [
                    'fecha' => ['Fecha', 'fecha'],
                    'jornada' => ['Jornada'],
                    'seccion' => ['Sección'],
                    'estudiantes' => ['Estudiantes'],
                    'capturasEnLaJornada' => ['Registros en la jornada'],
                ], vacio: 'No hay secciones sin captura en días con registros.', limite: 50, invertir: true),
            new Bloque('sin_cierre', 'Días sin cierre', 'Días lectivos pasados que no se cerraron, los más recientes primero. Se cierran desde Asistencia > Cierres.',
                'calidad_dias_sin_cierre', [
                    'fecha' => ['Fecha', 'fecha'],
                    'jornada' => ['Jornada'],
                    'registrosExistentes' => ['Registros del día'],
                ], vacio: 'Todos los días lectivos pasados están cerrados.', limite: 50, invertir: true),
        ];
    }
}
