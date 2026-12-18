<?php

namespace App\Filament\Analitica;

use App\Enums\Permiso;
use App\Filament\Concerns\CargaDiferida;
use App\Filament\Pages\SincronizacionNeo4j;
use App\Models\Carrera;
use App\Models\Jornada;
use App\Models\User;
use App\Services\ActitudinalService;
use App\Services\AnaliticaService;
use App\Services\SincronizacionNeo4jService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use RuntimeException;

/**
 * Base de los tableros de Analítica: pestañas opcionales (cada una con sus
 * propias consultas, solo se consulta la que está abierta), la barra de
 * filtros común (año, bimestre, sección, estudiante, ver por y separar por
 * periodo a la vista; jornada, nivel, grado y carrera en "Más filtros"),
 * sus gráficas y una tabla por cada consulta de
 * neo4j_metricas.cypher que declare el tablero. Los datos vienen de Neo4j,
 * al día con la última sincronización. Las consultas a Neo4j corren después de abrir la
 * página, con un indicador de carga mientras tanto.
 */
abstract class TableroAnalitica extends Page
{
    use CargaDiferida;

    public const NIVELES = [
        'INSTITUCION' => 'Institución', 'JORNADA' => 'Jornada', 'NIVEL' => 'Nivel', 'GRADO' => 'Grado',
        'SECCION' => 'Sección', 'CARRERA' => 'Carrera', 'ESTUDIANTE' => 'Estudiante',
    ];

    public const AGRUPACIONES = [
        'TOTAL' => 'No separar', 'ANIO' => 'Año', 'BIMESTRE' => 'Bimestre', 'MES' => 'Mes', 'SEMANA' => 'Semana', 'DIA' => 'Día',
    ];

    /** Columnas con nombres largos: ancho mínimo para que no se partan letra por letra. */
    private const ANCHOS = [
        'grupoNombre' => '15rem', 'grupo' => '15rem', 'seccion' => '15rem', 'seccionA' => '15rem',
        'seccionB' => '15rem', 'secciones' => '15rem', 'estudiante' => '11rem',
    ];

    /** Formatos y columnas en una sola línea ("100.00 %", "Bimestre 3 de 2026", "J663CJC"). */
    private const UNA_LINEA = ['num', 'pct', 'fecha', 'periodo', 'linea'];

    private const COLUMNAS_UNA_LINEA = ['codigoPersonal'];

    /** Filtros que viajan a Neo4j como enteros. */
    private const ENTEROS = ['anio', 'idPeriodo', 'idJornada', 'idGradoSeccion', 'idCarrera', 'idEstudiante'];

    protected static string|\UnitEnum|null $navigationGroup = 'Analítica';

    /** El tablero usa Agrupar por y Periodo de agrupación. */
    protected static bool $agrupa = true;

    /** El tablero define graficas(). */
    protected static bool $conGraficas = false;

    /** Agrupar por al abrir el tablero. */
    protected static string $nivelInicial = 'SECCION';

    /** @var array<string, mixed> */
    public array $seleccion = [];

    /** Pestaña abierta; va en la dirección (?ver=...) para poder enlazarla. */
    #[Url(as: 'ver')]
    public string $pestana = '';

    /** @var array<string, array{filas: list<array<string, mixed>>, crudas: list<array<string, mixed>>, total: int}> */
    protected array $resultados = [];

    protected ?string $error = null;

    /** @return list<Bloque> consultas de la pestaña abierta */
    abstract protected function bloques(): array;

    /**
     * Pestañas del tablero: clave => [etiqueta, qué muestra en una frase].
     * Sin pestañas, el tablero es una sola vista.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    protected function pestanas(): array
    {
        return [];
    }

    /** La pestaña abierta usa Ver por y Separar por periodo. */
    protected function agrupa(): bool
    {
        return static::$agrupa;
    }

    /** La pestaña abierta tiene gráficas (graficas()). */
    protected function conGraficas(): bool
    {
        return static::$conGraficas;
    }

    /**
     * Filtros propios que solo aplican en una pestaña: clave => pestaña.
     * En las demás pestañas no se envían a Neo4j.
     *
     * @return array<string, string>
     */
    protected function filtrosPorPestana(): array
    {
        return [];
    }

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Analitica);
    }

    public function mount(): void
    {
        $pestanas = $this->pestanas();
        if ($pestanas !== [] && ! isset($pestanas[$this->pestana])) {
            $this->pestana = (string) array_key_first($pestanas);
        }

        $this->seleccion = $this->seleccionInicial();
    }

    /** @return array<string, mixed> */
    protected function seleccionInicial(): array
    {
        // Sección y Estudiante son selects con búsqueda: en el navegador se enlazan
        // con $entangle, que solo funciona si la clave ya existe.
        return ['anio' => (int) now()->year, 'nivel' => static::$nivelInicial, 'agrupacion' => 'TOTAL', 'idGradoSeccion' => null, 'idEstudiante' => null] + $this->filtrosIniciales();
    }

    /** Cambia de pestaña (botones de pestañas.blade.php); los filtros se conservan. */
    public function verPestana(string $pestana): void
    {
        if (isset($this->pestanas()[$pestana])) {
            $this->pestana = $pestana;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('limpiarFiltros')
                ->label('Limpiar filtros')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(fn () => $this->seleccion = $this->seleccionInicial()),
        ];
    }

    public function getSubheading(): ?string
    {
        $ultima = app(SincronizacionNeo4jService::class)->ultima();

        return $ultima && $ultima['Resultado'] === 'Correcta'
            ? 'Datos de Neo4j sincronizados el '.Carbon::parse($ultima['Fecha'])->format('d/m/Y \a \l\a\s H:i').'.'
            : null;
    }

    /** @return array<string, mixed> valores iniciales de los filtros propios del tablero */
    protected function filtrosIniciales(): array
    {
        return [];
    }

    /** @return list<Component> filtros propios del tablero (umbrales, tipo) */
    protected function filtrosExtra(): array
    {
        return [];
    }

    public function filtros(Schema $schema): Schema
    {
        $analitica = app(AnaliticaService::class);
        $limpiar = fn (string ...$campos) => fn (Set $set) => array_map(fn ($c) => $set($c, null), $campos);
        $acotar = ['idJornada', 'codigoNivel', 'claveGrado', 'idCarrera'];

        return $schema
            ->statePath('seleccion')
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
            ->components([
                Select::make('anio')->label('Año')
                    ->options(fn () => $analitica->anios())
                    ->selectablePlaceholder(false)
                    ->live()
                    ->afterStateUpdated($limpiar('idPeriodo', 'claveGrado', 'idGradoSeccion')),
                Select::make('idPeriodo')->label('Bimestre')
                    ->options(fn (Get $get) => app(ActitudinalService::class)->bimestres((int) $get('anio')))
                    ->placeholder('Todo el año')
                    ->live(),
                Select::make('idGradoSeccion')->label('Sección')
                    ->options(fn (Get $get) => $analitica->secciones((int) $get('anio'), $get('idJornada') ? (int) $get('idJornada') : null, $get('codigoNivel'), $get('claveGrado')))
                    ->searchable()
                    ->placeholder('Todas')
                    ->live(),
                Select::make('idEstudiante')->label('Estudiante')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => $analitica->buscarEstudiantes($search))
                    ->getOptionLabelUsing(fn ($value) => $analitica->nombreEstudiante((int) $value))
                    ->placeholder('Todos')
                    ->live(),
                Select::make('nivel')->label('Ver por')
                    ->helperText('Qué es cada fila: una sección, un grado, un estudiante…')
                    ->options(self::NIVELES)
                    ->selectablePlaceholder(false)
                    ->visible(fn () => $this->agrupa())
                    ->live(),
                Select::make('agrupacion')->label('Separar por periodo')
                    ->helperText('Una fila por cada mes, semana o día')
                    ->options(self::AGRUPACIONES)
                    ->selectablePlaceholder(false)
                    ->visible(fn () => $this->agrupa())
                    ->live(),
                ...$this->filtrosExtra(),
                Section::make('Más filtros')
                    ->description('Jornada, nivel, grado y carrera')
                    ->collapsible()
                    ->collapsed(fn (Get $get) => collect($acotar)->every(fn ($c) => blank($get($c))))
                    ->compact()
                    ->secondary()
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                    ->components([
                        Select::make('idJornada')->label('Jornada')
                            ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all())
                            ->placeholder('Todas')
                            ->live()
                            ->afterStateUpdated($limpiar('idGradoSeccion')),
                        Select::make('codigoNivel')->label('Nivel')
                            ->options(fn () => $analitica->niveles())
                            ->placeholder('Todos')
                            ->live()
                            ->afterStateUpdated($limpiar('claveGrado', 'idGradoSeccion')),
                        Select::make('claveGrado')->label('Grado')
                            ->options(fn (Get $get) => $analitica->grados((int) $get('anio'), $get('codigoNivel')))
                            ->placeholder('Todos')
                            ->live()
                            ->afterStateUpdated($limpiar('idGradoSeccion')),
                        Select::make('idCarrera')->label('Carrera')
                            ->options(fn () => Carrera::query()->orderBy('Nombre_carrera')->pluck('Nombre_carrera', 'ID_carrera')->all())
                            ->placeholder('Todas')
                            ->live(),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        $sincronizacion = SincronizacionNeo4j::canAccess() ? SincronizacionNeo4j::getUrl() : null;

        return $schema->components([
            View::make('filament.analitica.pestanas')->viewData([
                'pestanas' => $this->pestanas(),
                'activa' => $this->pestana,
            ])->visible(fn () => $this->pestanas() !== []),
            Section::make('Filtros')
                ->collapsible()
                ->compact()
                ->components([EmbeddedSchema::make('filtros')]),
            Group::make()->schema(fn () => $this->cargado
                ? [...$this->seccionGraficas(), ...$this->resultadosNeo4j($sincronizacion)]
                : [$this->indicadorCarga('Consultando Neo4j…')]),
        ]);
    }

    /**
     * Gráficas del tablero, arriba de las tablas. Se arman con las filas
     * crudas de los bloques (crudas()) o con consultas propias.
     *
     * @return list<Component>
     */
    protected function graficas(): array
    {
        return [];
    }

    /** @return list<Component> */
    protected function seccionGraficas(): array
    {
        if (! $this->conGraficas() || ! $this->consultarTodo() || $this->error !== null) {
            return [];
        }

        try {
            $graficas = $this->graficas();
        } catch (RuntimeException $e) {
            report($e);
            $this->error = $e->getMessage();

            return [];
        }

        return [Grid::make(['default' => 1, 'lg' => 2])->components($graficas)];
    }

    /**
     * @param  array<string, mixed>  $datos  labels y datasets de Chart.js
     * @param  array<string, mixed>  $opciones
     */
    protected function grafica(string $titulo, ?string $descripcion, string $tipo, array $datos, array $opciones = []): View
    {
        return View::make('filament.graficas.grafica')->viewData([
            'titulo' => $titulo,
            'descripcion' => $descripcion,
            'tipo' => $tipo,
            'datos' => $datos,
            'opciones' => $opciones,
        ]);
    }

    /**
     * Gráfica de GraficasService::porGrupo(). Las barras van acostadas, con el
     * nombre de cada grupo a la izquierda en varias líneas: así los nombres
     * largos se leen completos en vez de inclinados o saltándose uno sí y otro
     * no. Las opciones de las barras se escriben como si fueran de pie (y es
     * el valor); aquí se cambian de eje.
     *
     * @param  array{tipo: string, datos: array<string, mixed>}  $porGrupo
     * @param  array<string, mixed>  $opcionesBarras
     * @param  array<string, mixed>  $opcionesLineas
     */
    protected function graficaPorGrupo(string $titulo, ?string $descripcion, array $porGrupo, array $opcionesBarras = [], array $opcionesLineas = []): View
    {
        if ($porGrupo['tipo'] !== 'bar') {
            return $this->grafica($titulo, $descripcion, $porGrupo['tipo'], $porGrupo['datos'], $opcionesLineas);
        }

        $escalas = $opcionesBarras['scales'] ?? [];
        $opciones = ['indexAxis' => 'y', 'scales' => [
            'x' => $escalas['y'] ?? [],
            'y' => ($escalas['x'] ?? []) + ['ticks' => ['autoSkip' => false]],
        ]] + array_diff_key($opcionesBarras, ['scales' => true]);

        // Alto según los grupos y las líneas de sus nombres, para que ninguno se encime.
        $lineas = array_sum(array_map(fn ($l) => max(2, count((array) $l)), $porGrupo['datos']['labels'] ?? []));
        $alto = max(18, round(5 + $lineas * 1.3, 1)).'rem';

        return $this->grafica($titulo, $descripcion, 'bar', $porGrupo['datos'], $opciones)
            ->viewData(['alto' => $alto]);
    }

    /** Se agrupa por periodo: las gráficas por grupo pasan a ser líneas en el tiempo. */
    protected function agrupaPorPeriodo(): bool
    {
        return $this->agrupa() && ($this->seleccion['agrupacion'] ?? 'TOTAL') !== 'TOTAL';
    }

    /** @return list<Component> el aviso de error y una sección por bloque */
    protected function resultadosNeo4j(?string $sincronizacion): array
    {
        return [
            Callout::make('No se pudo consultar Neo4j')
                ->description(fn () => $this->error.($sincronizacion ? ' Revise la conexión en Administración > Sincronización Neo4j.' : ' Avise a un administrador.'))
                ->danger()
                ->visible(fn () => $this->consultarTodo() && $this->error !== null),
            ...array_map(fn (Bloque $bloque) => $this->seccion($bloque), $this->bloques()),
        ];
    }

    /** Ejecuta las consultas del tablero una vez por petición. */
    protected function consultarTodo(): bool
    {
        foreach ($this->bloques() as $bloque) {
            $this->filas($bloque);
        }

        return true;
    }

    protected function seccion(Bloque $bloque): Section
    {
        $columnas = $this->columnas($bloque);

        $contenido = $bloque->resumen
            ? [Grid::make(['default' => 2, 'lg' => 4])->components(array_map(
                fn (string $clave, array $columna) => TextEntry::make("{$bloque->clave}.{$clave}")
                    ->label($columna[0])
                    ->state(fn () => $this->filas($bloque)[0][$clave] ?? null)
                    ->placeholder('—'),
                array_keys($columnas),
                $columnas,
            ))]
            : [RepeatableEntry::make($bloque->clave)
                ->hiddenLabel()
                ->state(fn () => $this->filas($bloque))
                ->placeholder(fn () => $this->error !== null ? 'Sin datos: Neo4j no respondió.' : ($bloque->vacio ?? 'Sin datos para estos filtros.'))
                ->extraAttributes(['style' => 'overflow-x: auto'])
                ->table(array_map(
                    fn (string $clave, array $columna) => TableColumn::make($columna[0])->wrapHeader()->width(self::ANCHOS[$clave] ?? null),
                    array_keys($columnas),
                    $columnas,
                ))
                ->schema(array_map(
                    function (string $clave, array $columna) {
                        $entrada = TextEntry::make($clave)->placeholder('—');

                        if (isset(self::ANCHOS[$clave])) {
                            // Nombres largos (grupo, sección): sin un mínimo la celda se encoge y parte el texto letra por letra.
                            $entrada->extraEntryWrapperAttributes(['style' => 'min-width: '.self::ANCHOS[$clave]]);
                        }

                        if (! in_array($columna[1] ?? 'texto', self::UNA_LINEA, true) && ! in_array($clave, self::COLUMNAS_UNA_LINEA, true)) {
                            return $entrada;
                        }

                        // La celda de Filament no reserva el ancho del texto: sin el mínimo, la
                        // columna se encoge y el texto se corta o se parte letra por letra.
                        return $entrada
                            ->extraAttributes(['style' => 'white-space: nowrap'])
                            ->extraEntryWrapperAttributes(fn (mixed $state) => ['style' => 'min-width: '.max(2, mb_strlen((string) $state)).'ch']);
                    },
                    array_keys($columnas),
                    $columnas,
                ))];

        return Section::make($bloque->titulo)
            ->description(fn () => $this->descripcion($bloque))
            ->collapsible()
            ->components($contenido);
    }

    /**
     * Columnas que se muestran: sin la de periodo cuando no se agrupa por
     * periodo (diría "Todo el periodo" en cada fila).
     *
     * @return array<string, array{0: string, 1?: string}>
     */
    protected function columnas(Bloque $bloque): array
    {
        return ! $this->agrupaPorPeriodo()
            ? array_diff_key($bloque->columnas, ['periodo' => true])
            : $bloque->columnas;
    }

    protected function descripcion(Bloque $bloque): ?string
    {
        $total = $this->resultados[$bloque->clave]['total'] ?? 0;
        $recorte = $total > $bloque->limite ? "Se muestran {$bloque->limite} de {$total} filas; use los filtros para acotar." : null;

        return trim(($bloque->descripcion ?? '').' '.($recorte ?? '')) ?: null;
    }

    /**
     * Filas de la consulta con solo las columnas del bloque, ya formateadas.
     *
     * @return list<array<string, mixed>>
     */
    protected function filas(Bloque $bloque): array
    {
        if (! isset($this->resultados[$bloque->clave])) {
            try {
                $filas = $this->error === null
                    ? app(AnaliticaService::class)->consultar($bloque->consulta, $bloque->parametros + $this->parametros())
                    : [];
            } catch (RuntimeException $e) {
                report($e);
                $this->error = $e->getMessage();
                $filas = [];
            }

            if ($bloque->invertir) {
                $filas = array_reverse($filas);
            }

            if ($bloque->preparar) {
                $filas = array_map($bloque->preparar, $filas);
            }

            $this->resultados[$bloque->clave] = [
                'total' => count($filas),
                'crudas' => array_slice($filas, 0, $bloque->limite),
                'filas' => array_map(fn (array $fila) => $this->formatear($fila, $this->columnas($bloque)), array_slice($filas, 0, $bloque->limite)),
            ];
        }

        return $this->resultados[$bloque->clave]['filas'];
    }

    /**
     * Filas de la consulta sin formatear, para las gráficas.
     *
     * @return list<array<string, mixed>>
     */
    protected function crudas(Bloque $bloque): array
    {
        $this->filas($bloque);

        return $this->resultados[$bloque->clave]['crudas'];
    }

    /** @return array<string, mixed> filtros elegidos con las claves de $p */
    public function parametros(): array
    {
        $p = [];
        foreach ($this->seleccion as $clave => $valor) {
            if (filled($valor)) {
                $p[$clave] = in_array($clave, self::ENTEROS, true) ? (int) $valor : $valor;
            }
        }

        if (! $this->agrupa()) {
            unset($p['nivel'], $p['agrupacion']);
        }

        foreach ($this->filtrosPorPestana() as $clave => $pestana) {
            if ($pestana !== $this->pestana) {
                unset($p[$clave]);
            }
        }

        // Igual que anio en las consultas que lo leen; las de calidad solo leen desde y hasta.
        if (isset($p['anio'])) {
            $p += ['desde' => "{$p['anio']}-01-01", 'hasta' => "{$p['anio']}-12-31"];
        }

        return $p;
    }

    /**
     * @param  array<string, mixed>  $fila
     * @param  array<string, array{0: string, 1?: string}>  $columnas
     * @return array<string, mixed>
     */
    protected function formatear(array $fila, array $columnas): array
    {
        $salida = [];
        foreach ($columnas as $clave => $columna) {
            $formato = $columna[1] ?? 'texto';
            $salida[$clave] = $formato === 'periodo' && ($this->seleccion['agrupacion'] ?? null) === 'SEMANA' && isset($fila[$clave])
                ? 'Semana del '.Carbon::parse($fila[$clave])->format('d/m/Y')
                : self::valor($fila[$clave] ?? null, $formato);
        }

        return $salida;
    }

    public static function valor(mixed $valor, string $formato): ?string
    {
        if ($valor === null || $valor === []) {
            return null;
        }

        return match ($formato) {
            'pct' => number_format((float) $valor, 2)."\u{A0}%",
            'num' => is_float($valor) ? number_format($valor, 2) : (string) $valor,
            'periodo' => self::periodo((string) $valor),
            'fecha' => Carbon::parse($valor)->format('d/m/Y'),
            'lista' => implode(', ', array_map(fn ($v) => (string) $v, (array) $valor)),
            'si_no' => $valor ? 'Sí' : 'No',
            'r' => self::correlacion((float) $valor),
            'titulo' => ucfirst(mb_strtolower(str_replace('_', ' ', (string) $valor))),
            'rango' => ucfirst((string) preg_replace('/^\d+\.\s*/', '', (string) $valor)),
            default => (string) $valor,
        };
    }

    /** TOTAL, 2026, 2026-B3, 2026-10, 2026-10-08 o una semana ISO como texto legible. */
    public static function periodo(string $periodo): string
    {
        return match (true) {
            $periodo === 'TOTAL' => 'Todo el periodo',
            (bool) preg_match('/^(\d{4})-B(\d)$/', $periodo, $m) => "Bimestre {$m[2]} de {$m[1]}",
            (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodo) => Carbon::parse($periodo)->format('d/m/Y'),
            (bool) preg_match('/^\d{4}-\d{2}$/', $periodo) => ucfirst(Carbon::parse("{$periodo}-01")->translatedFormat('F Y')),
            (bool) preg_match('/^(\d{4})-W(\d{2})$/', $periodo, $m) => "Semana {$m[2]} de {$m[1]}",
            default => $periodo,
        };
    }

    /** Coeficiente de correlación con su lectura: 0.45 (moderada, directa). */
    public static function correlacion(float $r): string
    {
        $fuerza = match (true) {
            abs($r) < 0.1 => 'sin relación',
            abs($r) < 0.3 => 'débil',
            abs($r) < 0.5 => 'moderada',
            default => 'fuerte',
        };

        return number_format($r, 2).' ('.$fuerza.(abs($r) < 0.1 ? '' : ($r > 0 ? ', directa' : ', inversa')).')';
    }
}
