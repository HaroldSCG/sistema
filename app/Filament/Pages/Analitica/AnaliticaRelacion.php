<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;

/** Analítica > Asistencia y conducta: relación entre asistencia, incidencias y punteo. */
class AnaliticaRelacion extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Asistencia y conducta';

    protected static ?string $title = 'Relación entre asistencia y conducta';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'analitica/relacion';

    protected function bloques(): array
    {
        return [
            new Bloque('resumen', 'Resumen',
                'Correlación de -1 a 1 entre estudiantes del filtro: cerca de 0 no hay relación; inversa quiere decir que cuando una sube la otra baja.',
                'relacion_resumen', [
                    'estudiantes' => ['Estudiantes'],
                    'estudiantesConIncidencias' => ['Con incidencias'],
                    'pctAsistenciaConIncidencias' => ['% asistencia con incidencias', 'pct'],
                    'pctAsistenciaSinIncidencias' => ['% asistencia sin incidencias', 'pct'],
                    'rAsistenciaVsPunteo' => ['Asistencia y punteo', 'r'],
                    'rAusenciasVsNegativas' => ['Ausencias e incidencias que restan', 'r'],
                    'rTardanzasVsNegativas' => ['Tardanzas e incidencias que restan', 'r'],
                    'rAusenciasVsGraves' => ['Ausencias e incidencias graves', 'r'],
                    'rTardanzasVsModeradas' => ['Tardanzas e incidencias moderadas', 'r'],
                    'rAsistenciaVsVariacionPunteo' => ['Asistencia y cambio de punteo', 'r'],
                ], resumen: true),
            new Bloque('rangos', 'Incidencias por rango de asistencia', null,
                'relacion_por_rango_asistencia', [
                    'rangoAsistencia' => ['Asistencia', 'rango'],
                    'estudiantes' => ['Estudiantes'],
                    'incidencias' => ['Incidencias'],
                    'promedioIncidencias' => ['Promedio', 'num'],
                    'promedioNegativas' => ['Promedio que restan', 'num'],
                    'promedioGraves' => ['Promedio graves', 'num'],
                    'promedioPunteo' => ['Punteo promedio', 'num'],
                ]),
            new Bloque('perfiles', 'Asistencia según incidencias', null,
                'patron_incidencias_vs_asistencia', [
                    'perfil' => ['Estudiantes con', 'rango'],
                    'estudiantes' => ['Estudiantes'],
                    'pctAsistencia' => ['% asistencia', 'pct'],
                    'pctTardanza' => ['% tardanza', 'pct'],
                    'pctAusencia' => ['% ausencia', 'pct'],
                    'promedioAusencias' => ['Ausencias promedio', 'num'],
                    'promedioPunteo' => ['Punteo promedio', 'num'],
                ]),
            new Bloque('estudiantes', 'Por estudiante', null,
                'relacion_por_estudiante', [
                    'estudiante' => ['Estudiante'],
                    'codigoPersonal' => ['Código'],
                    'grupoNombre' => ['Grupo'],
                    'pctAsistencia' => ['% asistencia', 'pct'],
                    'pctTardanza' => ['% tardanza', 'pct'],
                    'pctAusencia' => ['% ausencia', 'pct'],
                    'incidencias' => ['Incidencias'],
                    'graves' => ['Graves'],
                    'punteo' => ['Punteo', 'num'],
                    'variacionPunteo' => ['Cambio de punteo', 'num'],
                ]),
        ];
    }
}
