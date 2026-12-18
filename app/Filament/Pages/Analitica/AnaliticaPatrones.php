<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;

/**
 * Analítica > Patrones: une las antiguas páginas Asistencia y conducta y
 * Similitud, una por pestaña, con las mismas consultas de antes.
 * - Asistencia y conducta: relación entre asistencia, incidencias y punteo.
 * - Parecidos: secciones con perfiles parecidos y estudiantes parecidos a uno elegido.
 */
class AnaliticaPatrones extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Patrones';

    protected static ?string $title = 'Patrones de asistencia y conducta';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'analitica/patrones';

    protected function pestanas(): array
    {
        return [
            'relacion' => ['Asistencia y conducta', '¿Los que faltan más tienen más incidencias o menor punteo? Correlaciones y comparación por rangos.'],
            'parecidos' => ['Parecidos', 'Secciones con perfiles casi iguales y, al elegir un estudiante en los filtros, los 10 más parecidos a él.'],
        ];
    }

    protected function agrupa(): bool
    {
        return $this->pestana !== 'parecidos';
    }

    protected function bloques(): array
    {
        return $this->pestana === 'parecidos' ? $this->bloquesParecidos() : $this->bloquesRelacion();
    }

    /** @return list<Bloque> */
    private function bloquesRelacion(): array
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

    /** @return list<Bloque> */
    private function bloquesParecidos(): array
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
