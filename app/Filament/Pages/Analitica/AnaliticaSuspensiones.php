<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;
use App\Services\GraficasService;

/**
 * Analítica > Suspensiones: suspensiones por grupo y periodo (por su fecha
 * de inicio), los estudiantes con más días suspendidos y las categorías de
 * incidencia que las originaron. No cuenta las anuladas; los días
 * suspendidos ya no cuentan en la analítica de asistencia.
 */
class AnaliticaSuspensiones extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Suspensiones';

    protected static ?string $title = 'Analítica de suspensiones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-no-symbol';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'analitica/suspensiones';

    protected static bool $conGraficas = true;

    protected function graficas(): array
    {
        [$suspensiones] = $this->bloques();
        $porGrupo = app(GraficasService::class)->porGrupo($this->crudas($suspensiones), $this->agrupaPorPeriodo()
            ? ['suspensiones' => ['Suspensiones', GraficasService::SERIES[0]]]
            : [
                'suspensiones' => ['Suspensiones', GraficasService::SERIES[0]],
                'diasSuspendidos' => ['Días suspendidos', GraficasService::SERIES[1]],
            ], $this->agrupaPorPeriodo());

        return [
            $this->grafica(
                $this->agrupaPorPeriodo() ? 'Suspensiones en el tiempo' : 'Suspensiones por grupo',
                $this->agrupaPorPeriodo() ? 'Por la fecha en que empiezan; un grupo por línea (los primeros 8).' : 'Suspensiones y días lectivos suspendidos (los primeros 12 grupos).',
                $porGrupo['tipo'],
                $porGrupo['datos'],
            ),
        ];
    }

    protected function bloques(): array
    {
        return [
            new Bloque('suspensiones', 'Suspensiones por grupo y periodo',
                'Sin las anuladas. Días: días lectivos que quedaron o quedarán como Suspendido; esos días no cuentan en la asistencia.',
                'suspensiones_metricas', [
                    'grupoNombre' => ['Grupo'],
                    'periodo' => ['Periodo', 'periodo'],
                    'suspensiones' => ['Suspensiones'],
                    'estudiantes' => ['Estudiantes'],
                    'diasSuspendidos' => ['Días'],
                    'promedioDias' => ['Promedio de días', 'num'],
                    'enCurso' => ['En curso'],
                    'programadas' => ['Programadas'],
                    'levantadas' => ['Levantadas antes'],
                    'porIncidencia' => ['Por una incidencia'],
                ], vacio: 'No hay suspensiones con estos filtros.'),
            new Bloque('estudiantes', 'Estudiantes suspendidos', 'Los de más días suspendidos primero.',
                'suspensiones_estudiantes', [
                    'estudiante' => ['Estudiante'],
                    'secciones' => ['Sección', 'lista'],
                    'suspensiones' => ['Suspensiones'],
                    'diasSuspendidos' => ['Días'],
                    'ultimaSuspension' => ['Última', 'fecha'],
                ], vacio: 'Ningún estudiante suspendido con estos filtros.', limite: 50),
            new Bloque('categorias', 'Suspensiones por categoría de la incidencia', 'La incidencia aprobada desde la que se registró cada suspensión.',
                'suspensiones_por_categoria', [
                    'categoria' => ['Categoría'],
                    'clasificacion' => ['Gravedad', 'titulo'],
                    'suspensiones' => ['Suspensiones'],
                    'estudiantes' => ['Estudiantes'],
                    'diasSuspendidos' => ['Días'],
                ], vacio: 'No hay suspensiones con estos filtros.'),
        ];
    }
}
