<?php

namespace App\Services;

use App\Filament\Analitica\TableroAnalitica;
use App\Support\TiempoReal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Datos de las gráficas y tarjetas: consultas de neo4j_graficas.cypher
 * (y de los tableros) convertidas en datasets de Chart.js. Las del panel
 * se guardan en caché hasta la siguiente sincronización de Neo4j.
 */
class GraficasService
{
    /*
     * Los colores son variables del tema (public/css/tema/asistencia.css),
     * con un valor para el modo claro y otro para el oscuro; el complemento
     * de resources/views/filament/tema/graficas.blade.php las convierte en el
     * color de cada modo al dibujar.
     */

    /** Paleta categórica en orden fijo: cada jornada conserva su color aunque cambie la selección. */
    public const SERIES = ['var(--g-1)', 'var(--g-2)', 'var(--g-3)', 'var(--g-4)', 'var(--g-5)', 'var(--g-6)', 'var(--g-7)', 'var(--g-8)'];

    public const ESTADOS = [
        'Presentes' => 'var(--g-presentes)',
        'Tardes' => 'var(--g-tardes)',
        'Ausentes' => 'var(--g-ausentes)',
        'Sin registro' => 'var(--g-sin-registro)',
    ];

    public const CLASIFICACIONES = [
        'GRAVE' => ['Graves', 'var(--g-graves)'],
        'MODERADA' => ['Moderadas', 'var(--g-moderadas)'],
        'MENOR' => ['Menores', 'var(--g-menores)'],
        'RECONOCIMIENTO' => ['Reconocimientos', 'var(--g-reconocimientos)'],
    ];

    public const DIAS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    public function __construct(private readonly AnaliticaService $analitica) {}

    /**
     * Todo lo que muestra el panel para las jornadas y bimestres elegidos.
     *
     * @param  list<int>  $jornadas
     * @param  list<int>  $bimestres  ID_periodo
     * @param  list<int>|null  $secciones  alcance del docente (null = todas)
     * @return array{tarjetas: array<string, mixed>, asistencia: array<string, mixed>, estados: array<string, mixed>, incidencias: array<string, mixed>, secciones: array<string, mixed>}
     */
    public function panel(array $jornadas, array $bimestres, ?array $secciones): array
    {
        sort($jornadas);
        sort($bimestres);
        $p = ['jornadas' => $jornadas, 'bimestres' => $bimestres, 'secciones' => $secciones];
        $clave = 'graficas.panel.'.md5(json_encode([$p, now()->toDateString(), TiempoReal::versionNeo4j()]));

        return Cache::remember($clave, now()->addMinutes(10), function () use ($p) {
            $asistencia = $this->analitica->consultar('panel_asistencia', $p);
            $estudiantes = $this->analitica->consultar('panel_estudiantes', $p)[0] ?? [];
            $incidencias = $this->analitica->consultar('panel_incidencias', $p);

            return [
                'tarjetas' => $this->tarjetas($asistencia, $estudiantes, $incidencias),
                'asistencia' => $this->asistenciaSemanal($asistencia),
                'estados' => $this->estados($asistencia),
                'incidencias' => $this->incidenciasSemanales($incidencias),
                'secciones' => $this->seccionesConAusencias($asistencia),
            ];
        });
    }

    /**
     * @param  list<array<string, mixed>>  $asistencia
     * @param  array<string, mixed>  $estudiantes
     * @param  list<array<string, mixed>>  $incidencias
     * @return array<string, mixed>
     */
    protected function tarjetas(array $asistencia, array $estudiantes, array $incidencias): array
    {
        $total = fn (string $campo) => array_sum(array_column($asistencia, $campo));
        $esperados = $total('esperados');
        $presentes = $total('presentes');
        $tardanzas = $total('tardanzas');
        $ausencias = $total('ausencias');

        $porSemana = [];
        foreach ($asistencia as $fila) {
            $s = &$porSemana[$fila['semana']];
            $s['esperados'] = ($s['esperados'] ?? 0) + $fila['esperados'];
            $s['presentes'] = ($s['presentes'] ?? 0) + $fila['presentes'];
            $s['tardanzas'] = ($s['tardanzas'] ?? 0) + $fila['tardanzas'];
            $s['ausencias'] = ($s['ausencias'] ?? 0) + $fila['ausencias'];
            unset($s);
        }
        ksort($porSemana);

        $faltasPorSemana = array_fill_keys(array_keys($porSemana), 0);
        $faltas = ['GRAVE' => 0, 'MODERADA' => 0, 'MENOR' => 0, 'RECONOCIMIENTO' => 0];
        foreach ($incidencias as $fila) {
            $faltas[$fila['clasificacion']] = ($faltas[$fila['clasificacion']] ?? 0) + $fila['cantidad'];
            if ($fila['clasificacion'] !== 'RECONOCIMIENTO') {
                $faltasPorSemana[$fila['semana']] = ($faltasPorSemana[$fila['semana']] ?? 0) + $fila['cantidad'];
            }
        }
        ksort($faltasPorSemana);

        return [
            'esperados' => $esperados,
            'presentes' => $presentes,
            'tardanzas' => $tardanzas,
            'ausencias' => $ausencias,
            'pctAsistencia' => self::pct($presentes, $esperados),
            'pctPuntualidad' => self::pct($presentes, $presentes + $tardanzas),
            'pctAusencia' => self::pct($ausencias, $esperados),
            'tendenciaAsistencia' => array_values(array_map(fn ($s) => self::pct($s['presentes'], $s['esperados']) ?? 0, $porSemana)),
            'tendenciaPuntualidad' => array_values(array_map(fn ($s) => self::pct($s['presentes'], $s['presentes'] + $s['tardanzas']) ?? 0, $porSemana)),
            'tendenciaAusencias' => array_values(array_column($porSemana, 'ausencias')),
            'tendenciaFaltas' => array_values($faltasPorSemana),
            'estudiantes' => (int) ($estudiantes['estudiantes'] ?? 0),
            'enAlerta' => (int) ($estudiantes['enAlerta'] ?? 0),
            'punteoPromedio' => $estudiantes['punteoPromedio'] ?? null,
            'conPunteoBajo' => (int) ($estudiantes['conPunteoBajo'] ?? 0),
            'punteoBajo' => $estudiantes['punteoBajo'] ?? 7,
            'faltas' => $faltas['GRAVE'] + $faltas['MODERADA'] + $faltas['MENOR'],
            'graves' => $faltas['GRAVE'],
            'reconocimientos' => $faltas['RECONOCIMIENTO'],
        ];
    }

    /**
     * % de asistencia por semana, una línea por jornada.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, mixed>
     */
    protected function asistenciaSemanal(array $filas): array
    {
        $semanas = array_values(array_unique(array_column($filas, 'semana')));
        sort($semanas);

        $jornadas = [];
        foreach ($filas as $fila) {
            $j = &$jornadas[$fila['idJornada']];
            $j['nombre'] = $fila['jornada'];
            $j['semanas'][$fila['semana']]['esperados'] = ($j['semanas'][$fila['semana']]['esperados'] ?? 0) + $fila['esperados'];
            $j['semanas'][$fila['semana']]['presentes'] = ($j['semanas'][$fila['semana']]['presentes'] ?? 0) + $fila['presentes'];
            unset($j);
        }
        ksort($jornadas);

        return [
            'labels' => array_map(fn (string $s) => self::semana($s), $semanas),
            'datasets' => array_values(array_map(fn (int $id, array $j) => [
                'label' => $j['nombre'],
                'data' => array_map(fn (string $s) => isset($j['semanas'][$s]) ? self::pct($j['semanas'][$s]['presentes'], $j['semanas'][$s]['esperados']) : null, $semanas),
                'borderColor' => self::colorJornada($id),
                'backgroundColor' => self::colorJornada($id),
                'tension' => 0.3,
                'spanGaps' => true,
            ], array_keys($jornadas), $jornadas)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, mixed>
     */
    protected function estados(array $filas): array
    {
        $valores = [
            'Presentes' => array_sum(array_column($filas, 'presentes')),
            'Tardes' => array_sum(array_column($filas, 'tardanzas')),
            'Ausentes' => array_sum(array_column($filas, 'ausencias')),
            'Sin registro' => array_sum(array_column($filas, 'esperados')) - array_sum(array_column($filas, 'registrados')),
        ];

        if ($valores['Sin registro'] === 0) {
            unset($valores['Sin registro']);
        }

        return [
            'labels' => array_keys($valores),
            'datasets' => [[
                'label' => 'Registros',
                'data' => array_values($valores),
                'backgroundColor' => array_values(array_intersect_key(self::ESTADOS, $valores)),
            ]],
        ];
    }

    /**
     * Incidencias aprobadas por semana: las que restan apiladas por
     * gravedad y los reconocimientos en su propia columna.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, mixed>
     */
    protected function incidenciasSemanales(array $filas): array
    {
        $semanas = array_values(array_unique(array_column($filas, 'semana')));
        sort($semanas);

        $conteo = [];
        foreach ($filas as $fila) {
            $conteo[$fila['clasificacion']][$fila['semana']] = $fila['cantidad'];
        }

        return [
            'labels' => array_map(fn (string $s) => self::semana($s), $semanas),
            'datasets' => array_values(array_map(fn (string $clave, array $c) => [
                'label' => $c[0],
                'data' => array_map(fn (string $s) => $conteo[$clave][$s] ?? 0, $semanas),
                'backgroundColor' => $c[1],
                'stack' => $clave === 'RECONOCIMIENTO' ? 'reconocimientos' : 'faltas',
                'borderRadius' => 4,
            ], array_keys(self::CLASIFICACIONES), self::CLASIFICACIONES)),
        ];
    }

    /**
     * Las secciones con más ausencias (en % de sus registros), con sus tardanzas.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, mixed>
     */
    protected function seccionesConAusencias(array $filas, int $cuantas = 6): array
    {
        // Con una sola jornada, su nombre sobra en cada etiqueta.
        $unaJornada = count(array_unique(array_column($filas, 'idJornada'))) === 1;
        $secciones = [];
        foreach ($filas as $fila) {
            $s = &$secciones[$fila['idGradoSeccion']];
            $s['nombre'] = $unaJornada ? explode(' · ', self::nombreCorto($fila['seccion']))[0] : self::nombreCorto($fila['seccion']);
            foreach (['esperados', 'ausencias', 'tardanzas'] as $campo) {
                $s[$campo] = ($s[$campo] ?? 0) + $fila[$campo];
            }
            unset($s);
        }

        $secciones = array_filter($secciones, fn ($s) => $s['esperados'] > 0 && $s['ausencias'] > 0);
        uasort($secciones, fn ($a, $b) => $b['ausencias'] / $b['esperados'] <=> $a['ausencias'] / $a['esperados']);
        $secciones = array_slice($secciones, 0, $cuantas, true);

        return [
            'labels' => array_values(array_column($secciones, 'nombre')),
            'datasets' => [
                [
                    'label' => '% ausencias',
                    'data' => array_values(array_map(fn ($s) => self::pct($s['ausencias'], $s['esperados']), $secciones)),
                    'backgroundColor' => self::ESTADOS['Ausentes'],
                    'borderRadius' => 4,
                ],
                [
                    'label' => '% tardanzas',
                    'data' => array_values(array_map(fn ($s) => self::pct($s['tardanzas'], $s['esperados']), $secciones)),
                    'backgroundColor' => self::ESTADOS['Tardes'],
                    'borderRadius' => 4,
                ],
            ],
        ];
    }

    /**
     * Gráfica de un tablero: una medida por grupo (barras) o, si se agrupa
     * por periodo, por periodo con una línea por grupo (los más grandes).
     *
     * @param  list<array<string, mixed>>  $filas  filas crudas de la consulta
     * @param  array<string, array{0: string, 1: string}>  $medidas  columna => [etiqueta, color]
     * @return array{tipo: string, datos: array<string, mixed>}
     */
    public function porGrupo(array $filas, array $medidas, bool $porPeriodo, bool $apilar = false, int $grupos = 12): array
    {
        if ($porPeriodo) {
            $periodos = array_values(array_unique(array_column($filas, 'periodo')));
            sort($periodos);
            $medida = array_key_first($medidas);
            $porGrupo = [];
            foreach ($filas as $fila) {
                $porGrupo[$fila['grupoNombre']][$fila['periodo']] = $fila[$medida];
            }
            $porGrupo = array_slice($porGrupo, 0, count(self::SERIES), true);

            return ['tipo' => 'line', 'datos' => [
                'labels' => array_map(fn ($p) => TableroAnalitica::periodo((string) $p), $periodos),
                'datasets' => array_values(array_map(fn (string $grupo, array $valores, int $i) => [
                    'label' => self::nombreCorto($grupo),
                    'data' => array_map(fn ($p) => $valores[$p] ?? null, $periodos),
                    'borderColor' => self::SERIES[$i],
                    'backgroundColor' => self::SERIES[$i],
                    'tension' => 0.3,
                    'spanGaps' => true,
                ], array_keys($porGrupo), $porGrupo, array_keys(array_values($porGrupo)))),
            ]];
        }

        $filas = array_slice($filas, 0, $grupos);

        return ['tipo' => 'bar', 'datos' => [
            'labels' => array_map(fn ($f) => self::enLineas(self::nombreCorto((string) $f['grupoNombre'])), $filas),
            'datasets' => array_values(array_map(fn (string $columna, array $m) => [
                'label' => $m[0],
                'data' => array_map(fn ($f) => $f[$columna] ?? 0, $filas),
                'backgroundColor' => $m[1],
                'borderRadius' => 4,
            ] + ($apilar ? ['stack' => 'total'] : []), array_keys($medidas), $medidas)),
        ]];
    }

    /**
     * Asistencia por día de la semana con los filtros de un tablero.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    public function diaSemana(array $p): array
    {
        $filas = $this->analitica->consultar('asistencia_dia_semana', $p);

        return [
            'labels' => array_map(fn ($f) => self::DIAS[(int) $f['diaSemana']] ?? (string) $f['diaSemana'], $filas),
            'datasets' => [
                ['label' => '% ausencias', 'data' => array_column($filas, 'pctAusencia'), 'backgroundColor' => self::ESTADOS['Ausentes'], 'borderRadius' => 4],
                ['label' => '% tardanzas', 'data' => array_column($filas, 'pctTardanza'), 'backgroundColor' => self::ESTADOS['Tardes'], 'borderRadius' => 4],
            ],
        ];
    }

    /** Color fijo de una jornada según su lugar entre todas las jornadas. */
    public static function colorJornada(int $idJornada): string
    {
        static $orden = null;
        $orden ??= array_flip(DB::table('Jornada')->orderBy('ID_jornada')->pluck('ID_jornada')->map(fn ($id) => (int) $id)->all());

        return self::SERIES[($orden[$idJornada] ?? $idJornada) % count(self::SERIES)];
    }

    public static function pct(int|float $parte, int|float $total): ?float
    {
        return $total > 0 ? round(100 * $parte / $total, 1) : null;
    }

    /** Lunes de la semana: "12 ene". */
    public static function semana(string $lunes): string
    {
        return rtrim(Carbon::parse($lunes)->translatedFormat('j M'), '.');
    }

    /**
     * Nombre de grupo en varias líneas para el eje de una gráfica: la jornada
     * en su propia línea y el resto partido por palabras en líneas de hasta
     * $ancho caracteres ("4to Diversificado - Bachillerato en Ciencias y
     * Letras A · Vespertina" → 3 o 4 líneas cortas en vez de una muy larga).
     *
     * @return list<string>
     */
    public static function enLineas(string $nombre, int $ancho = 22): array
    {
        $lineas = [];
        foreach (explode(' · ', $nombre) as $parte) {
            $lineas = [...$lineas, ...explode("\n", wordwrap($parte, $ancho, "\n"))];
        }

        return $lineas;
    }

    /** "4to Primaria, Sección A (2026) · Matutina" como "4to Primaria A · Matutina": el año ya lo da el filtro. */
    public static function nombreCorto(string $nombre): string
    {
        return trim((string) preg_replace(['/\s*\(\d{4}\)/', '/,\s*Sección\s+/u'], ['', ' '], $nombre));
    }
}
