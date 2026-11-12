<?php

namespace App\Services;

use App\Filament\Analitica\TableroAnalitica;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reportes > Exportar reportes: asistencia y actitudinal por estudiante,
 * sección, nivel académico o carrera, con los filtros elegidos.
 *
 * Las tablas salen de MySQL (v_asistencia_detalle y v_resumen_actitudinal),
 * así que funcionan aunque Neo4j no responda; las gráficas salen de Neo4j
 * (asistencia_metricas, punteo_actitudinal e incidencias_metricas) y solo
 * se incluyen si Neo4j está funcionando. La asistencia cuenta solo días
 * cerrados y sin feriado ni suspensión, como el resto de los reportes.
 */
class ReportesService
{
    public const TIPOS = [
        'ESTUDIANTE' => 'Estudiante',
        'SECCION' => 'Sección',
        'NIVEL' => 'Nivel académico',
        'CARRERA' => 'Carrera',
    ];

    /** Tipos que puede pedir un docente guía: los demás mezclan secciones que no son suyas. */
    public const TIPOS_DOCENTE = ['ESTUDIANTE', 'SECCION'];

    /** Punteo por debajo del cual un estudiante cuenta como "punteo bajo". */
    public const PUNTEO_BAJO = 7;

    /** Grupos por gráfica de barras. */
    public const GRUPOS_GRAFICA = 15;

    /** Colores fijos (el reporte se imprime en blanco). */
    public const COLORES = [
        'presentes' => '#2e7d32', 'tardes' => '#f2a900', 'ausentes' => '#c62828',
        'graves' => '#b71c1c', 'moderadas' => '#ef6c00', 'menores' => '#fbc02d', 'reconocimientos' => '#2e7d32',
        'punteo' => '#1f5f99',
        'series' => ['#1f5f99', '#e07b00', '#2e7d32', '#8e44ad', '#c62828', '#00838f', '#6d4c41', '#546e7a'],
    ];

    public function __construct(
        private readonly AnaliticaService $analitica,
        private readonly SincronizacionNeo4jService $neo4j,
    ) {}

    /**
     * Valores de la petición, validados y con sus valores por defecto.
     *
     * @param  array<string, mixed>  $entrada
     * @return array{tipo: string, anio: int, idPeriodo: ?int, idJornada: ?int, niveles: list<int>, carreras: list<int>, secciones: list<int>, estudiantes: list<int>, porBimestre: bool, asistencia: bool, actitudinal: bool, graficas: bool}
     */
    public static function normalizar(array $entrada): array
    {
        $enteros = fn (mixed $valor) => array_values(array_unique(array_filter(array_map('intval', (array) ($valor ?? [])), fn (int $v) => $v > 0)));
        $contenido = (array) ($entrada['contenido'] ?? []);
        $si = fn (string $clave) => in_array($clave, $contenido, true) || filter_var($entrada[$clave] ?? false, FILTER_VALIDATE_BOOL);

        return [
            'tipo' => array_key_exists((string) ($entrada['tipo'] ?? ''), self::TIPOS) ? (string) $entrada['tipo'] : 'SECCION',
            'anio' => (int) ($entrada['anio'] ?? 0) ?: (int) now()->year,
            'idPeriodo' => ((int) ($entrada['idPeriodo'] ?? 0)) ?: null,
            'idJornada' => ((int) ($entrada['idJornada'] ?? 0)) ?: null,
            'niveles' => $enteros($entrada['niveles'] ?? []),
            'carreras' => $enteros($entrada['carreras'] ?? []),
            'secciones' => $enteros($entrada['secciones'] ?? []),
            'estudiantes' => $enteros($entrada['estudiantes'] ?? []),
            'porBimestre' => filter_var($entrada['porBimestre'] ?? false, FILTER_VALIDATE_BOOL),
            'asistencia' => $si('asistencia'),
            'actitudinal' => $si('actitudinal'),
            'graficas' => $si('graficas'),
        ];
    }

    /**
     * Todo lo que muestra el reporte.
     *
     * @param  array<string, mixed>  $f  salida de normalizar()
     * @param  list<int>|null  $alcance  secciones que puede ver el usuario (null = todas)
     * @return array<string, mixed>
     */
    public function generar(array $f, ?array $alcance): array
    {
        $secciones = $this->secciones($f['anio']);
        $tablas = [];
        $claves = [];

        if ($f['asistencia']) {
            [$tablas[], $clavesAsistencia] = $this->tablaAsistencia($f, $alcance, $secciones);
            $claves += $clavesAsistencia;
        }

        if ($f['actitudinal']) {
            [$tablas[], $clavesActitudinal] = $this->tablaActitudinal($f, $alcance, $secciones);
            $claves += $clavesActitudinal;
        }

        $graficas = [];
        $errorGraficas = null;
        if ($f['graficas']) {
            $errorGraficas = $this->neo4j->errorConexion();
            if ($errorGraficas === null) {
                try {
                    $graficas = $this->graficas($f, array_keys($claves), $alcance);
                } catch (RuntimeException $e) {
                    report($e);
                    $errorGraficas = $e->getMessage();
                }
            }
        }

        return [
            'titulo' => $this->titulo($f),
            'filtros' => $this->descripcionFiltros($f, $secciones),
            'tablas' => $tablas,
            'graficas' => $graficas,
            'errorGraficas' => $errorGraficas,
            'sincronizacion' => $f['graficas'] ? $this->neo4j->ultima() : null,
        ];
    }

    public function titulo(array $f): string
    {
        $que = match (true) {
            $f['asistencia'] && $f['actitudinal'] => 'Asistencia y actitudinal',
            $f['actitudinal'] => 'Actitudinal',
            default => 'Asistencia',
        };

        return $que.' por '.mb_strtolower(self::TIPOS[$f['tipo']]);
    }

    /**
     * Secciones del año con su texto y su orden (nivel, grado, sección, jornada).
     *
     * @return array<int, array{texto: string, jornada: string, orden: int, nivel: int, carrera: ?int, idJornada: int}>
     */
    public function secciones(int $anio): array
    {
        $filas = DB::table('Grado_seccion as gs')
            ->join('Jornada as j', 'j.ID_jornada', '=', 'gs.ID_jornada')
            ->where('gs.Anio', $anio)
            ->orderBy('gs.ID_nivel')->orderBy('gs.Grado')->orderBy('gs.Seccion')->orderBy('gs.ID_jornada')
            ->selectRaw('gs.ID_gradoseccion, gs.ID_nivel, gs.ID_carrera, gs.ID_jornada, fn_texto_grado_seccion(gs.ID_gradoseccion) AS texto, j.Nombre_jornada')
            ->get();

        $secciones = [];
        foreach ($filas as $i => $fila) {
            $secciones[(int) $fila->ID_gradoseccion] = [
                'texto' => (string) $fila->texto,
                'jornada' => (string) $fila->Nombre_jornada,
                'orden' => $i,
                'nivel' => (int) $fila->ID_nivel,
                'carrera' => $fila->ID_carrera === null ? null : (int) $fila->ID_carrera,
                'idJornada' => (int) $fila->ID_jornada,
            ];
        }

        return $secciones;
    }

    // ---------------------------------------------------------------------
    // Asistencia
    // ---------------------------------------------------------------------

    /**
     * @return array{0: array<string, mixed>, 1: array<string, true>} la tabla y las claves de grupo (para Neo4j)
     */
    protected function tablaAsistencia(array $f, ?array $alcance, array $secciones): array
    {
        $medidas = 'COUNT(DISTINCT ID_estudiante) AS estudiantes, COUNT(*) AS registros,
            SUM(ID_estado = 1) AS presentes, SUM(ID_estado = 2) AS tardes, SUM(ID_estado = 3) AS ausentes,
            SUM(ID_estado = 1 AND Justificada) AS justificadas';

        $base = fn () => $this->filtrar(DB::table('v_asistencia_detalle')->where('Cuenta_en_metricas', 1), $f, $alcance);

        $filas = $this->agrupar($base(), $f, $medidas)->get()->map(fn ($r) => (array) $r)->all();
        $total = (array) $base()->selectRaw($medidas)->first();

        $estudiante = $f['tipo'] === 'ESTUDIANTE';
        $columnas = [
            ...$this->columnasGrupo($f),
            ...($estudiante ? [] : [['Estudiantes', 'num']]),
            [$estudiante ? 'Días' : 'Registros', 'num'],
            ['Presentes', 'num'], ['Tardes', 'num'], ['Ausentes', 'num'], ['Justificadas', 'num'],
            ['% asistencia', 'num'], ['% tardanza', 'num'], ['% ausencia', 'num'],
        ];

        $celdas = fn (array $m) => [
            ...($estudiante ? [] : [(string) (int) $m['estudiantes']]),
            (string) (int) $m['registros'],
            (string) (int) $m['presentes'], (string) (int) $m['tardes'], (string) (int) $m['ausentes'], (string) (int) $m['justificadas'],
            self::pct((int) $m['presentes'] + (int) $m['tardes'], (int) $m['registros']),
            self::pct((int) $m['tardes'], (int) $m['registros']),
            self::pct((int) $m['ausentes'], (int) $m['registros']),
        ];

        $sumar = function (array $filas) {
            $m = ['estudiantes' => count(array_unique(array_column($filas, 'ID_estudiante'))) ?: array_sum(array_column($filas, 'estudiantes'))];
            foreach (['registros', 'presentes', 'tardes', 'ausentes', 'justificadas'] as $c) {
                $m[$c] = array_sum(array_map('intval', array_column($filas, $c)));
            }

            return $m;
        };

        return $this->armarTabla(
            'Asistencia',
            'Solo días lectivos ya cerrados, sin feriados, suspensiones de jornada ni días en que el estudiante estuvo suspendido. % asistencia: presentes y tardes sobre los registros; una justificación aprobada convierte la ausencia en presente (columna Justificadas).',
            $f, $secciones, $filas, $total, $columnas, $celdas, $sumar,
        );
    }

    // ---------------------------------------------------------------------
    // Actitudinal
    // ---------------------------------------------------------------------

    /**
     * @return array{0: array<string, mixed>, 1: array<string, true>}
     */
    protected function tablaActitudinal(array $f, ?array $alcance, array $secciones): array
    {
        $medidas = 'COUNT(DISTINCT ID_estudiante) AS estudiantes, COUNT(*) AS n,
            SUM(Punteo_final) AS suma_punteo, MIN(Punteo_final) AS min_punteo, MAX(Punteo_final) AS max_punteo,
            SUM(Punteo_final < '.self::PUNTEO_BAJO.') AS bajos,
            SUM(Incidencias_aplicadas) AS incidencias, SUM(Graves) AS graves, SUM(Moderadas) AS moderadas,
            SUM(Menores) AS menores, SUM(Reconocimientos) AS reconocimientos,
            SUM(Total_restado) AS restado, SUM(Total_sumado) AS sumado';

        $base = fn () => $this->filtrar(DB::query()->fromSub($this->baseActitudinal($f['anio']), 'b'), $f, $alcance);

        $filas = $this->agrupar($base(), $f, $medidas)->get()->map(fn ($r) => (array) $r)->all();
        $total = (array) $base()->selectRaw($medidas)->first();

        $estudiante = $f['tipo'] === 'ESTUDIANTE';
        $columnas = [
            ...$this->columnasGrupo($f),
            ...($estudiante
                ? [[$f['porBimestre'] || $f['idPeriodo'] ? 'Punteo' : 'Punteo promedio', 'num']]
                : [['Estudiantes', 'num'], ['Punteo promedio', 'num'], ['Mínimo', 'num'], ['Con menos de '.self::PUNTEO_BAJO, 'num']]),
            ['Incidencias', 'num'], ['Graves', 'num'], ['Moderadas', 'num'], ['Menores', 'num'], ['Reconocimientos', 'num'],
            ['Puntos restados', 'num'], ['Puntos sumados', 'num'],
        ];

        $celdas = fn (array $m) => [
            ...($estudiante
                ? [self::numero((int) $m['n'] > 0 ? $m['suma_punteo'] / $m['n'] : null)]
                : [(string) (int) $m['estudiantes'], self::numero((int) $m['n'] > 0 ? $m['suma_punteo'] / $m['n'] : null), self::numero($m['min_punteo']), (string) (int) $m['bajos']]),
            (string) (int) $m['incidencias'], (string) (int) $m['graves'], (string) (int) $m['moderadas'], (string) (int) $m['menores'], (string) (int) $m['reconocimientos'],
            self::numero($m['restado']), self::numero($m['sumado']),
        ];

        $sumar = function (array $filas) {
            $m = ['estudiantes' => count(array_unique(array_column($filas, 'ID_estudiante'))) ?: array_sum(array_column($filas, 'estudiantes'))];
            foreach (['n', 'suma_punteo', 'bajos', 'incidencias', 'graves', 'moderadas', 'menores', 'reconocimientos', 'restado', 'sumado'] as $c) {
                $m[$c] = array_sum(array_map('floatval', array_column($filas, $c)));
            }
            $m['min_punteo'] = $filas === [] ? null : min(array_column($filas, 'min_punteo'));
            $m['max_punteo'] = $filas === [] ? null : max(array_column($filas, 'max_punteo'));

            return $m;
        };

        return $this->armarTabla(
            'Control actitudinal',
            'Punteo de cada bimestre (empieza en 10 puntos); sin bimestre elegido, el promedio de los bimestres del año. Incidencias: las aprobadas. El estudiante cuenta en la última sección en la que estuvo inscrito ese año.',
            $f, $secciones, $filas, $total, $columnas, $celdas, $sumar,
        );
    }

    /**
     * Punteo por estudiante y bimestre del año, con la sección del
     * estudiante (la última de su historial en ese año).
     */
    protected function baseActitudinal(int $anio): Builder
    {
        return DB::table('v_resumen_actitudinal as r')
            ->join('Historial_estudiante as h', 'h.ID_historial', '=', DB::raw('(SELECT h2.ID_historial FROM Historial_estudiante h2
                JOIN Grado_seccion g2 ON g2.ID_gradoseccion = h2.ID_gradoseccion
                WHERE h2.ID_estudiante = r.ID_estudiante AND g2.Anio = r.Anio
                ORDER BY h2.Fecha_inicio DESC, h2.ID_historial DESC LIMIT 1)'))
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->where('r.Anio', $anio)
            ->select([
                'r.ID_estudiante', 'r.Codigo_personal', DB::raw('r.Estudiante AS Nombre_completo'), 'r.Anio', 'r.ID_periodo', 'r.Bimestre',
                'r.Punteo_final', 'r.Total_sumado', 'r.Total_restado', 'r.Incidencias_aplicadas',
                'r.Graves', 'r.Moderadas', 'r.Menores', 'r.Reconocimientos',
                'gs.ID_gradoseccion', 'gs.ID_nivel', 'gs.ID_carrera', 'gs.ID_jornada',
            ]);
    }

    // ---------------------------------------------------------------------
    // Consultas comunes
    // ---------------------------------------------------------------------

    /** Filtros del reporte sobre una consulta con las columnas de v_asistencia_detalle. */
    protected function filtrar(Builder $q, array $f, ?array $alcance): Builder
    {
        $q->where('Anio', $f['anio'])
            ->when($f['idPeriodo'], fn ($q, $v) => $q->where('ID_periodo', $v))
            ->when($f['idJornada'], fn ($q, $v) => $q->where('ID_jornada', $v))
            ->when($f['niveles'], fn ($q, $v) => $q->whereIn('ID_nivel', $v))
            ->when($f['carreras'], fn ($q, $v) => $q->whereIn('ID_carrera', $v))
            ->when($f['secciones'], fn ($q, $v) => $q->whereIn('ID_gradoseccion', $v))
            ->when($f['estudiantes'] && $f['tipo'] === 'ESTUDIANTE', fn ($q) => $q->whereIn('ID_estudiante', $f['estudiantes']))
            ->when($f['tipo'] === 'CARRERA', fn ($q) => $q->whereNotNull('ID_carrera'));

        if ($alcance !== null) {
            $q->whereIn('ID_gradoseccion', $alcance === [] ? [0] : $alcance);
        }

        return $q;
    }

    protected function agrupar(Builder $q, array $f, string $medidas): Builder
    {
        $claves = match ($f['tipo']) {
            'ESTUDIANTE' => ['ID_estudiante', 'ID_gradoseccion'],
            'SECCION' => ['ID_gradoseccion'],
            'NIVEL' => ['ID_nivel'],
            'CARRERA' => ['ID_carrera'],
        };

        if ($f['porBimestre']) {
            $claves[] = 'Bimestre';
        }

        $extra = $f['tipo'] === 'ESTUDIANTE' ? 'MAX(Codigo_personal) AS codigo, MAX(Nombre_completo) AS nombre, ' : '';

        return $q->groupBy($claves)->selectRaw(implode(', ', $claves).', '.$extra.$medidas);
    }

    /** @return list<array{0: string, 1: string}> */
    protected function columnasGrupo(array $f): array
    {
        $columnas = match ($f['tipo']) {
            'ESTUDIANTE' => [['Código', 'texto'], ['Estudiante', 'texto']],
            'SECCION' => [['Sección', 'texto'], ['Jornada', 'texto']],
            'NIVEL' => [['Nivel académico', 'texto']],
            'CARRERA' => [['Carrera', 'texto']],
        };

        return $f['porBimestre'] ? [...$columnas, ['Bimestre', 'num']] : $columnas;
    }

    /**
     * Ordena las filas, las separa por sección cuando el reporte es por
     * estudiante y les pone nombre, subtotales y total.
     *
     * @param  list<array<string, mixed>>  $filas
     * @param  array<string, mixed>  $total
     * @param  list<array{0: string, 1: string}>  $columnas
     * @return array{0: array<string, mixed>, 1: array<string, true>}
     */
    protected function armarTabla(string $titulo, string $descripcion, array $f, array $secciones, array $filas, array $total, array $columnas, callable $celdas, callable $sumar): array
    {
        $nombres = match ($f['tipo']) {
            'NIVEL' => DB::table('Nivel_academico')->pluck('Nombre_nivel', 'ID_nivel')->all(),
            'CARRERA' => DB::table('Carrera')->pluck('Nombre_carrera', 'ID_carrera')->all(),
            default => [],
        };
        $codigosNivel = $f['tipo'] === 'NIVEL' ? DB::table('Nivel_academico')->pluck('Codigo_nivel', 'ID_nivel')->all() : [];

        $orden = fn (array $r) => match ($f['tipo']) {
            'ESTUDIANTE' => [$secciones[$r['ID_gradoseccion']]['orden'] ?? PHP_INT_MAX, mb_strtolower((string) $r['nombre']), (int) $r['ID_estudiante'], (int) ($r['Bimestre'] ?? 0)],
            'SECCION' => [$secciones[$r['ID_gradoseccion']]['orden'] ?? PHP_INT_MAX, (int) ($r['Bimestre'] ?? 0)],
            'NIVEL' => [(int) $r['ID_nivel'], (int) ($r['Bimestre'] ?? 0)],
            'CARRERA' => [mb_strtolower((string) ($nombres[$r['ID_carrera']] ?? '')), (int) ($r['Bimestre'] ?? 0)],
        };
        usort($filas, fn (array $a, array $b) => $orden($a) <=> $orden($b));

        $claves = [];
        $nombreGrupo = function (array $r) use ($f, $secciones, $nombres, $codigosNivel, &$claves): array {
            [$clave, $texto] = match ($f['tipo']) {
                'ESTUDIANTE' => [(string) $r['ID_estudiante'], [(string) $r['codigo'], (string) $r['nombre']]],
                'SECCION' => [(string) $r['ID_gradoseccion'], [$secciones[$r['ID_gradoseccion']]['texto'] ?? '—', $secciones[$r['ID_gradoseccion']]['jornada'] ?? '—']],
                'NIVEL' => [(string) ($codigosNivel[$r['ID_nivel']] ?? $r['ID_nivel']), [(string) ($nombres[$r['ID_nivel']] ?? '—')]],
                'CARRERA' => [(string) $r['ID_carrera'], [(string) ($nombres[$r['ID_carrera']] ?? '—')]],
            };
            $claves[$clave] = true;

            return $f['porBimestre'] ? [...$texto, $r['Bimestre'] === null ? '—' : (string) $r['Bimestre']] : $texto;
        };

        $grupos = [];
        if ($f['tipo'] === 'ESTUDIANTE') {
            foreach ($filas as $r) {
                $grupos[$r['ID_gradoseccion']][] = $r;
            }
            $grupos = array_map(fn (int $idSeccion, array $filasGrupo) => [
                'titulo' => isset($secciones[$idSeccion]) ? $secciones[$idSeccion]['texto'].' · '.$secciones[$idSeccion]['jornada'] : 'Sección '.$idSeccion,
                'filas' => array_map(fn (array $r) => [...$nombreGrupo($r), ...$celdas($r)], $filasGrupo),
                'total' => count($grupos) > 1 ? ['Subtotal de la sección', ...array_fill(0, count($this->columnasGrupo($f)) - 1, ''), ...$celdas($sumar($filasGrupo))] : null,
            ], array_keys($grupos), $grupos);
        } else {
            $grupos = [[
                'titulo' => null,
                'filas' => array_map(fn (array $r) => [...$nombreGrupo($r), ...$celdas($r)], $filas),
                'total' => null,
            ]];
        }

        $vacio = $filas === [];

        return [[
            'titulo' => $titulo,
            'descripcion' => $descripcion,
            'columnas' => $columnas,
            'grupos' => $vacio ? [] : $grupos,
            'total' => $vacio ? null : ['Total', ...array_fill(0, count($this->columnasGrupo($f)) - 1, ''), ...$celdas($total)],
            'filas' => count($filas),
        ], $claves];
    }

    // ---------------------------------------------------------------------
    // Gráficas (Neo4j)
    // ---------------------------------------------------------------------

    /**
     * Gráficas de Neo4j, solo de los grupos que salieron en las tablas
     * (Neo4j recibe un solo valor por filtro; el resto se filtra aquí).
     *
     * @param  list<string>  $claves
     * @return list<array<string, mixed>>
     */
    protected function graficas(array $f, array $claves, ?array $alcance): array
    {
        if ($claves === []) {
            return [];
        }

        $p = ['anio' => $f['anio'], 'nivel' => $f['tipo'], 'agrupacion' => 'TOTAL',
            'desde' => "{$f['anio']}-01-01", 'hasta' => "{$f['anio']}-12-31"];
        $p += array_filter([
            'idPeriodo' => $f['idPeriodo'],
            'idJornada' => $f['idJornada'],
            'codigoNivel' => count($f['niveles']) === 1 ? DB::table('Nivel_academico')->where('ID_nivel', $f['niveles'][0])->value('Codigo_nivel') : null,
            'idCarrera' => count($f['carreras']) === 1 ? $f['carreras'][0] : null,
            'idGradoSeccion' => count($f['secciones']) === 1 ? $f['secciones'][0] : null,
            'idEstudiante' => $f['tipo'] === 'ESTUDIANTE' && count($f['estudiantes']) === 1 ? $f['estudiantes'][0] : null,
        ]);

        $permitidas = array_fill_keys($claves, true);
        $filtrar = fn (array $filas) => array_values(array_filter($filas, fn (array $fila) => isset($permitidas[(string) $fila['grupo']])));
        $nombre = fn (array $fila) => self::corto((string) $fila['grupoNombre']);
        $quien = mb_strtolower(self::TIPOS[$f['tipo']]);
        $graficas = [];

        if ($f['asistencia']) {
            $filas = $filtrar($this->analitica->consultar('asistencia_metricas', $p));
            if ($f['tipo'] === 'ESTUDIANTE') {
                usort($filas, fn ($a, $b) => ($a['pctAusencia'] + $a['pctTardanza'] <=> $b['pctAusencia'] + $b['pctTardanza']) * -1);
            }
            $filas = array_slice($filas, 0, self::GRUPOS_GRAFICA);

            $graficas[] = [
                'titulo' => 'Asistencia por '.$quien,
                'descripcion' => ($f['tipo'] === 'ESTUDIANTE' ? 'Los '.self::GRUPOS_GRAFICA.' estudiantes con más ausencias y tardanzas. ' : '').'En % de los días lectivos con obligación de asistir.',
                'tipo' => 'bar',
                'datos' => [
                    'labels' => array_map($nombre, $filas),
                    'datasets' => [
                        ['label' => 'Presentes', 'data' => array_column($filas, 'pctAsistencia'), 'backgroundColor' => self::COLORES['presentes'], 'stack' => 't'],
                        ['label' => 'Tardes', 'data' => array_column($filas, 'pctTardanza'), 'backgroundColor' => self::COLORES['tardes'], 'stack' => 't'],
                        ['label' => 'Ausentes', 'data' => array_column($filas, 'pctAusencia'), 'backgroundColor' => self::COLORES['ausentes'], 'stack' => 't'],
                    ],
                ],
                'opciones' => ['indexAxis' => 'y', 'scales' => ['y' => ['stacked' => true], 'x' => ['stacked' => true, 'max' => 100, 'ticks' => ['callback' => '%']]]],
            ];

            $graficas[] = $this->tendenciaAsistencia($f, $p, $permitidas);
        }

        if ($f['actitudinal']) {
            $punteo = $filtrar($this->analitica->consultar('punteo_actitudinal', $p));
            usort($punteo, fn ($a, $b) => ($a['punteoActual'] ?? 10) <=> ($b['punteoActual'] ?? 10));
            $punteo = array_slice($punteo, 0, self::GRUPOS_GRAFICA);

            $graficas[] = [
                'titulo' => 'Punteo actitudinal por '.$quien,
                'descripcion' => 'Los '.self::GRUPOS_GRAFICA.' con el punteo promedio más bajo (de 0 a 10).',
                'tipo' => 'bar',
                'datos' => [
                    'labels' => array_map($nombre, $punteo),
                    'datasets' => [['label' => 'Punteo promedio', 'data' => array_column($punteo, 'punteoActual'), 'backgroundColor' => self::COLORES['punteo']]],
                ],
                'opciones' => ['indexAxis' => 'y', 'scales' => ['x' => ['min' => 0, 'max' => 10]], 'plugins' => ['legend' => ['display' => false]]],
            ];

            $incidencias = $filtrar($this->analitica->consultar('incidencias_metricas', $p));
            $totales = ['graves' => 0, 'moderadas' => 0, 'menores' => 0, 'reconocimientos' => 0];
            foreach ($incidencias as $fila) {
                foreach ($totales as $c => $v) {
                    $totales[$c] = $v + (int) ($fila[$c] ?? 0);
                }
            }
            usort($incidencias, fn ($a, $b) => ((int) $b['totalIncidencias']) <=> ((int) $a['totalIncidencias']));
            $incidencias = array_slice(array_filter($incidencias, fn ($r) => (int) $r['totalIncidencias'] > 0), 0, self::GRUPOS_GRAFICA);

            $graficas[] = [
                'titulo' => 'Incidencias por clasificación',
                'descripcion' => 'Incidencias aprobadas de todos los grupos del reporte.',
                'tipo' => 'doughnut',
                'datos' => [
                    'labels' => ['Graves', 'Moderadas', 'Menores', 'Reconocimientos'],
                    'datasets' => [['data' => array_values($totales), 'backgroundColor' => [self::COLORES['graves'], self::COLORES['moderadas'], self::COLORES['menores'], self::COLORES['reconocimientos']]]],
                ],
                'opciones' => ['plugins' => ['legend' => ['position' => 'right']]],
            ];

            $graficas[] = [
                'titulo' => 'Incidencias por '.$quien,
                'descripcion' => 'Los '.self::GRUPOS_GRAFICA.' con más incidencias aprobadas.',
                'tipo' => 'bar',
                'datos' => [
                    'labels' => array_map($nombre, array_values($incidencias)),
                    'datasets' => array_map(fn (string $c, string $etiqueta) => [
                        'label' => $etiqueta, 'data' => array_map(fn ($r) => (int) $r[$c], array_values($incidencias)), 'backgroundColor' => self::COLORES[$c], 'stack' => 't',
                    ], array_keys($totales), ['Graves', 'Moderadas', 'Menores', 'Reconocimientos']),
                ],
                'opciones' => ['indexAxis' => 'y', 'scales' => ['y' => ['stacked' => true], 'x' => ['stacked' => true, 'ticks' => ['precision' => 0]]]],
            ];
        }

        return array_values(array_filter($graficas));
    }

    /**
     * % de asistencia en el tiempo: por bimestre en el año, o por semana
     * dentro del bimestre elegido. Una línea por grupo si son pocos; si no,
     * una sola con el total de los grupos del reporte.
     *
     * @param  array<string, true>  $permitidas
     * @return array<string, mixed>|null
     */
    protected function tendenciaAsistencia(array $f, array $p, array $permitidas): ?array
    {
        $agrupacion = $f['idPeriodo'] ? 'SEMANA' : 'BIMESTRE';
        $filas = array_values(array_filter(
            $this->analitica->consultar('asistencia_metricas', ['agrupacion' => $agrupacion] + $p),
            fn (array $fila) => isset($permitidas[(string) $fila['grupo']]),
        ));

        $periodos = array_values(array_unique(array_column($filas, 'periodo')));
        if (count($periodos) < 2) {
            return null; // Un solo punto no muestra ninguna tendencia.
        }

        sort($periodos);
        $etiquetas = array_map(fn ($periodo) => $agrupacion === 'SEMANA'
            ? 'Semana del '.Carbon::parse($periodo)->format('d/m')
            : TableroAnalitica::periodo((string) $periodo), $periodos);

        $porGrupo = [];
        foreach ($filas as $fila) {
            $porGrupo[$fila['grupo']]['nombre'] = $fila['grupoNombre'];
            $porGrupo[$fila['grupo']]['periodos'][$fila['periodo']] = $fila;
        }

        $series = count(self::COLORES['series']);
        if (count($porGrupo) <= $series) {
            $datasets = array_map(fn (array $g, int $i) => [
                'label' => self::corto((string) $g['nombre']),
                'data' => array_map(fn ($periodo) => isset($g['periodos'][$periodo])
                    ? round(100 * ($g['periodos'][$periodo]['presentes'] + $g['periodos'][$periodo]['tardanzas']) / max(1, $g['periodos'][$periodo]['registrosEsperados']), 2)
                    : null, $periodos),
                'borderColor' => self::COLORES['series'][$i],
                'backgroundColor' => self::COLORES['series'][$i],
                'tension' => 0.3,
                'spanGaps' => true,
            ], array_values($porGrupo), array_keys(array_values($porGrupo)));
        } else {
            $datasets = [[
                'label' => 'Total del reporte',
                'data' => array_map(function ($periodo) use ($filas) {
                    $delPeriodo = array_filter($filas, fn ($r) => $r['periodo'] === $periodo);
                    $esperados = array_sum(array_column($delPeriodo, 'registrosEsperados'));

                    return $esperados > 0 ? round(100 * (array_sum(array_column($delPeriodo, 'presentes')) + array_sum(array_column($delPeriodo, 'tardanzas'))) / $esperados, 2) : null;
                }, $periodos),
                'borderColor' => self::COLORES['series'][0],
                'backgroundColor' => self::COLORES['series'][0],
                'tension' => 0.3,
            ]];
        }

        return [
            'titulo' => '% de asistencia por '.($agrupacion === 'SEMANA' ? 'semana' : 'bimestre'),
            'descripcion' => count($porGrupo) <= $series ? 'Presentes y tardes en % de los días con obligación de asistir.' : 'Total de los '.count($porGrupo).' grupos del reporte.',
            'tipo' => 'line',
            'datos' => ['labels' => $etiquetas, 'datasets' => $datasets],
            'opciones' => ['scales' => ['y' => ['suggestedMin' => 50, 'max' => 100, 'ticks' => ['callback' => '%']]]],
        ];
    }

    // ---------------------------------------------------------------------
    // Texto
    // ---------------------------------------------------------------------

    /** @return list<array{0: string, 1: string}> etiqueta y valor de los filtros elegidos */
    public function descripcionFiltros(array $f, array $secciones): array
    {
        $lista = fn (array $valores) => implode(', ', $valores);
        $lineas = [['Año', (string) $f['anio']]];
        $lineas[] = ['Periodo', $f['idPeriodo'] ? (string) (app(ActitudinalService::class)->bimestres($f['anio'])[$f['idPeriodo']] ?? '—') : 'Todo el año'];

        if ($f['idJornada']) {
            $lineas[] = ['Jornada', (string) DB::table('Jornada')->where('ID_jornada', $f['idJornada'])->value('Nombre_jornada')];
        }
        if ($f['niveles']) {
            $lineas[] = ['Niveles', $lista(DB::table('Nivel_academico')->whereIn('ID_nivel', $f['niveles'])->orderBy('ID_nivel')->pluck('Nombre_nivel')->all())];
        }
        if ($f['carreras']) {
            $lineas[] = ['Carreras', $lista(DB::table('Carrera')->whereIn('ID_carrera', $f['carreras'])->orderBy('Nombre_carrera')->pluck('Nombre_carrera')->all())];
        }
        if ($f['secciones']) {
            $lineas[] = ['Secciones', $lista(array_map(fn ($id) => $secciones[$id]['texto'] ?? (string) $id, $f['secciones']))];
        }
        if ($f['estudiantes'] && $f['tipo'] === 'ESTUDIANTE') {
            $nombres = DB::table('Estudiante')->whereIn('ID_estudiante', $f['estudiantes'])->orderBy('Apellido')
                ->selectRaw("CONCAT(Nombre, ' ', Apellido) AS n")->pluck('n')->all();
            $lineas[] = ['Estudiantes', count($nombres) > 6 ? count($nombres).' seleccionados' : $lista($nombres)];
        }
        if ($f['porBimestre']) {
            $lineas[] = ['Detalle', 'Desglosado por bimestre'];
        }

        return $lineas;
    }

    public static function pct(int $parte, int $total): string
    {
        return $total > 0 ? number_format(100 * $parte / $total, 2).' %' : '—';
    }

    public static function numero(mixed $valor): string
    {
        return $valor === null ? '—' : number_format((float) $valor, 2);
    }

    /** Nombres de sección largos acortados para las etiquetas de las gráficas. */
    public static function corto(string $nombre): string
    {
        $nombre = (string) preg_replace(['/,\s*Secci[oó]n\s+/u', '/\s*\(\d{4}\)/'], [' ', ''], $nombre);

        return mb_strimwidth($nombre, 0, 55, '…');
    }
}
