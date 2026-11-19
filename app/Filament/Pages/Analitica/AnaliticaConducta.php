<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;
use App\Services\GraficasService;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;

/**
 * Analítica > Conducta: une las antiguas páginas de Incidencias, Punteo
 * actitudinal y Suspensiones, una por pestaña, con las mismas consultas y
 * gráficas de antes. Solo se consulta la pestaña abierta.
 * - Incidencias: conteos, variación, distribución y días sin incidencias.
 * - Punteo actitudinal: promedio por grupo y cambios fuertes entre bimestres.
 * - Suspensiones: por grupo y periodo (por su fecha de inicio), estudiantes
 *   con más días suspendidos y categorías de incidencia que las originaron.
 *   No cuenta las anuladas; los días suspendidos no cuentan en la asistencia.
 */
class AnaliticaConducta extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Conducta';

    protected static ?string $title = 'Analítica de conducta';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'analitica/conducta';

    protected function pestanas(): array
    {
        return [
            'incidencias' => ['Incidencias', 'Incidencias aprobadas por gravedad, cambio frente al periodo anterior y días sin incidencias.'],
            'punteo' => ['Punteo actitudinal', 'Promedio del punteo por grupo y estudiantes que subieron o bajaron 2 puntos o más.'],
            'suspensiones' => ['Suspensiones', 'Suspensiones disciplinarias por grupo, estudiantes suspendidos y faltas que las originaron.'],
        ];
    }

    protected function conGraficas(): bool
    {
        return $this->pestana !== 'punteo';
    }

    protected function filtrosPorPestana(): array
    {
        return ['movimiento' => 'incidencias'];
    }

    protected function filtrosExtra(): array
    {
        return [
            Select::make('movimiento')->label('Tipo de incidencia')
                ->options(['RESTA' => 'Solo las que restan', 'SUMA' => 'Solo reconocimientos'])
                ->placeholder('Todas')
                ->visible(fn () => $this->pestana === 'incidencias')
                ->live(),
        ];
    }

    protected function graficas(): array
    {
        return match ($this->pestana) {
            'suspensiones' => $this->graficasSuspensiones(),
            'punteo' => [],
            default => $this->graficasIncidencias(),
        };
    }

    protected function bloques(): array
    {
        return match ($this->pestana) {
            'punteo' => $this->bloquesPunteo(),
            'suspensiones' => $this->bloquesSuspensiones(),
            default => $this->bloquesIncidencias(),
        };
    }

    /** @return list<Component> */
    private function graficasIncidencias(): array
    {
        [$incidencias, , $distribucion] = $this->bloquesIncidencias();
        $colores = GraficasService::CLASIFICACIONES;
        $porGrupo = app(GraficasService::class)->porGrupo($this->crudas($incidencias), $this->agrupaPorPeriodo()
            ? ['totalIncidencias' => ['Incidencias', GraficasService::SERIES[0]]]
            : [
                'graves' => $colores['GRAVE'],
                'moderadas' => $colores['MODERADA'],
                'menores' => $colores['MENOR'],
                'reconocimientos' => $colores['RECONOCIMIENTO'],
            ], $this->agrupaPorPeriodo(), apilar: true);

        $estudiantes = [];
        foreach ($this->crudas($distribucion) as $fila) {
            $estudiantes[$fila['cantidadIncidencias']] = ($estudiantes[$fila['cantidadIncidencias']] ?? 0) + $fila['estudiantes'];
        }
        ksort($estudiantes, SORT_NATURAL);

        return [
            $this->grafica(
                $this->agrupaPorPeriodo() ? 'Incidencias en el tiempo' : 'Incidencias por grupo',
                $this->agrupaPorPeriodo() ? 'Incidencias aprobadas; un grupo por línea (los primeros 8).' : 'Aprobadas, por gravedad (los primeros 12 grupos).',
                $porGrupo['tipo'],
                $porGrupo['datos'],
                $porGrupo['tipo'] === 'bar' ? ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true]]] : [],
            ),
            $this->grafica('Estudiantes según cuántas incidencias tienen', 'Todos los grupos juntos.', 'bar', [
                'labels' => array_map(fn ($c) => $c === '1' ? '1 incidencia' : "{$c} incidencias", array_map('strval', array_keys($estudiantes))),
                'datasets' => [[
                    'label' => 'Estudiantes',
                    'data' => array_values($estudiantes),
                    'backgroundColor' => GraficasService::SERIES[0],
                    'borderRadius' => 4,
                ]],
            ], ['plugins' => ['legend' => ['display' => false]]]),
        ];
    }

    /** @return list<Component> */
    private function graficasSuspensiones(): array
    {
        [$suspensiones] = $this->bloquesSuspensiones();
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

    /** @return list<Bloque> */
    private function bloquesIncidencias(): array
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

    /** @return list<Bloque> */
    private function bloquesPunteo(): array
    {
        return [
            new Bloque('punteo', 'Punteo por grupo', 'Promedio del punteo actual y su cambio frente al bimestre anterior.',
                'punteo_actitudinal', [
                    'grupoNombre' => ['Grupo'],
                    'estudiantes' => ['Estudiantes'],
                    'punteoActual' => ['Punteo', 'num'],
                    'punteoAnterior' => ['Bimestre anterior', 'num'],
                    'variacionAbsoluta' => ['Cambio', 'num'],
                    'variacionPorcentual' => ['Cambio %', 'pct'],
                    'punteoMinimo' => ['Mínimo', 'num'],
                    'punteoMaximo' => ['Máximo', 'num'],
                ]),
            new Bloque('cambios', 'Cambios de 2 puntos o más', 'Estudiantes cuyo punteo subió o bajó al menos 2 puntos entre dos bimestres seguidos.',
                'patron_cambio_punteo', [
                    'estudiante' => ['Estudiante'],
                    'codigoPersonal' => ['Código'],
                    'secciones' => ['Sección', 'lista'],
                    'bimestres' => ['Bimestres', 'linea'],
                    'punteos' => ['Punteo', 'linea'],
                    'cambioConSigno' => ['Cambio', 'linea'],
                    'tendencia' => ['Tendencia', 'titulo'],
                ], vacio: 'Ningún estudiante cambió 2 puntos o más entre bimestres.',
                preparar: fn (array $fila) => [
                    'bimestres' => self::bimestres($fila['bimestreAnterior'] ?? null, $fila['bimestre'] ?? null),
                    'punteos' => self::numero($fila['punteoAnterior'] ?? null).' → '.self::numero($fila['punteoActual'] ?? null),
                    'cambioConSigno' => isset($fila['cambio']) ? ((float) $fila['cambio'] > 0 ? '+' : '').self::numero($fila['cambio']) : null,
                ] + $fila),
        ];
    }

    /** @return list<Bloque> */
    private function bloquesSuspensiones(): array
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

    /** "2026-B3" y "2026-B4" → "3 → 4 de 2026"; entre años, "4 de 2025 → 1 de 2026". */
    public static function bimestres(?string $de, ?string $a): ?string
    {
        $partes = fn (?string $periodo) => preg_match('/^(\d{4})-B(\d)$/', (string) $periodo, $m) ? [$m[1], $m[2]] : null;

        [$anioDe, $numDe] = $partes($de) ?? [null, $de];
        [$anioA, $numA] = $partes($a) ?? [null, $a];

        if ($numDe === null || $numA === null) {
            return null;
        }

        return $anioDe === $anioA
            ? "{$numDe} → {$numA}".($anioA ? " de {$anioA}" : '')
            : "{$numDe} de {$anioDe} → {$numA} de {$anioA}";
    }

    private static function numero(mixed $valor): string
    {
        return $valor === null ? '—' : str_replace('-', '−', number_format((float) $valor, 2));
    }
}
