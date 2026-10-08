<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;

/** Analítica > Calidad de datos: días con registros faltantes, posibles fallas de captura y días sin cierre. */
class AnaliticaCalidad extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Calidad de datos';

    protected static ?string $title = 'Calidad de datos';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'analitica/calidad';

    protected static bool $agrupa = false;

    protected function bloques(): array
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
