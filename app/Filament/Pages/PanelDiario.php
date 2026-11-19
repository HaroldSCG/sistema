<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\CargaDiferida;
use App\Filament\Pages\Analitica\AnaliticaAlertas;
use App\Filament\Pages\Analitica\AnaliticaAsistencia;
use App\Filament\Pages\Analitica\AnaliticaConducta;
use App\Models\Jornada;
use App\Models\User;
use App\Services\AsistenciaService;
use App\Services\GraficasService;
use App\Support\Alcance;
use App\Support\TiempoReal;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Panel diario: primera pantalla de todos. Arriba se eligen las jornadas y
 * los bimestres (al entrar: las jornadas con clases hoy y el bimestre
 * actual). Debajo, una tarjeta por jornada con el estado del día y sus
 * conteos, las tarjetas y gráficas del bimestre (de Neo4j, con un
 * indicador de carga mientras llegan), las secciones sin captura y los pendientes.
 * Se actualiza solo: por WebSocket (Reverb) cuando se registra algo o
 * termina una sincronización, o cada minuto si no hay Reverb. El docente
 * guía sin otros roles solo ve sus secciones.
 */
class PanelDiario extends Dashboard
{
    use CargaDiferida;
    use HasFiltersForm;

    protected static ?string $title = 'Panel diario';

    protected static ?string $navigationLabel = 'Panel diario';

    /** @var array<int, array{inscritos: int, presentes: int, tardes: int, ausentes: int, suspendidos: int, sin_registro: int}>|null */
    protected ?array $conteos = null;

    /** Mientras se recalculan las gráficas por un cambio de filtro, se ven atenuadas y con brillo. */
    private const ATENUAR = ['wire:loading.delay.class' => 'carga-atenuada', 'wire:target' => 'filters'];

    /** @var array<string, mixed>|null */
    protected ?array $graficas = null;

    protected ?string $errorGraficas = null;

    /** La cuenta Lector QR solo abre la pantalla de escaneo. */
    public static function canAccess(): bool
    {
        return ! Alcance::esLectorQr(User::actual());
    }

    /** Al entrar se calcula la selección del día; no se arrastra la de otra visita. */
    public function persistsFiltersInSession(): bool
    {
        return false;
    }

    public function getSubheading(): ?string
    {
        return ucfirst(now()->translatedFormat('l j \d\e F \d\e Y'));
    }

    /**
     * Selección inicial: la que venga en la dirección (si es válida) o las
     * jornadas que tienen hoy como día lectivo y el bimestre actual.
     */
    public function mount(): void
    {
        $jornadas = $this->validas($this->filters['jornadas'] ?? [], $this->opcionesJornadas()) ?: $this->jornadasDeHoy();
        $bimestres = $this->validas($this->filters['bimestres'] ?? [], $this->opcionesBimestres()) ?: $this->bimestreActual($jornadas);

        $this->filters = ['jornadas' => $jornadas, 'bimestres' => $bimestres];
        $this->getFiltersForm()->fill($this->filters);
    }

    /** @return array<string, string> */
    protected function getListeners(): array
    {
        return [...parent::getListeners(), ...TiempoReal::escuchas('actualizarEnVivo')];
    }

    /**
     * Llega un aviso por WebSocket o vence la consulta periódica: con volver
     * a dibujar basta (las gráficas de Neo4j salen de caché hasta que la
     * sincronización cambia su versión).
     *
     * @param  array<string, mixed>  $evento
     */
    public function actualizarEnVivo(array $evento = []): void {}

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'md' => 1, 'xl' => 1, '2xl' => 1])
            ->components([
                CheckboxList::make('jornadas')
                    ->label('Jornadas')
                    ->options(fn () => $this->opcionesJornadas())
                    ->columns(['default' => 2, 'sm' => 3, 'lg' => 6])
                    ->gridDirection(GridDirection::Row)
                    ->afterStateUpdated($this->alMenosUna('jornadas', 'Deje al menos una jornada seleccionada.')),
                CheckboxList::make('bimestres')
                    ->label('Bimestres de '.now()->year)
                    ->options(fn () => $this->opcionesBimestres())
                    ->descriptions(fn () => $this->fechasBimestres())
                    ->columns(['default' => 2, 'lg' => 4])
                    ->gridDirection(GridDirection::Row)
                    ->afterStateUpdated($this->alMenosUna('bimestres', 'Deje al menos un bimestre seleccionado.')),
            ]);
    }

    /** Si se desmarca la última opción, vuelve a quedar marcada. */
    protected function alMenosUna(string $campo, string $aviso): Closure
    {
        return function (?array $state, ?array $old, Set $set) use ($campo, $aviso): void {
            if (blank($state)) {
                $set($campo, $old ?: $this->filters[$campo] ?? []);
                Notification::make()->title($aviso)->warning()->send();
            }
        };
    }

    public function content(Schema $schema): Schema
    {
        $usuario = User::actual();

        if (! Alcance::veFichas($usuario)) {
            return $schema->components([
                Callout::make('Su cuenta no tiene datos de asistencia que mostrar')
                    ->description('Pida a un administrador los permisos que necesita.')
                    ->info(),
            ]);
        }

        return $schema->components([
            Section::make()
                ->compact()
                ->components([EmbeddedSchema::make('filtersForm')]),
            Grid::make(['default' => 1, 'lg' => 2])->schema(fn () => array_map(
                fn (Jornada $jornada) => $this->tarjeta($jornada),
                array_values(array_filter($this->jornadas(), fn (Jornada $j) => in_array((int) $j->ID_jornada, $this->elegidas('jornadas'), true))),
            )),
            Group::make()->schema(fn () => $this->cargado
                ? $this->bimestre()
                : [$this->indicadorCarga('Cargando gráficas…')]),
            Section::make('Secciones sin captura')
                ->description('Tienen inscritos y ningún registro hoy, aunque su jornada ya empezó a registrar.')
                ->visible(fn () => $this->sinCaptura() !== [])
                ->components([
                    RepeatableEntry::make('sin_captura')
                        ->hiddenLabel()
                        ->state(fn () => $this->sinCaptura())
                        ->table([
                            TableColumn::make('Sección'),
                            TableColumn::make('Jornada'),
                            TableColumn::make('Inscritos'),
                            TableColumn::make(''),
                        ])
                        ->schema([
                            TextEntry::make('Seccion'),
                            TextEntry::make('Nombre_jornada'),
                            TextEntry::make('Inscritos'),
                            TextEntry::make('ID_gradoseccion')
                                ->formatStateUsing(fn () => 'Pasar lista')
                                ->url(fn ($state) => PasarLista::getUrl(['seccion' => $state]))
                                ->color('primary')
                                ->visible(fn () => PasarLista::canAccess()),
                        ]),
                ]),
            Section::make('Pendientes')
                ->columns(['default' => 1, 'md' => 3])
                ->visible(fn () => Alcance::veTodo($usuario))
                ->components([
                    TextEntry::make('justificaciones')
                        ->label('Justificaciones por resolver')
                        ->state(fn () => DB::table('Justificacion_inasistencia')->where('Estado_justificacion', 1)->count())
                        ->size('lg'),
                    TextEntry::make('actitudinal')
                        ->label('Solicitudes actitudinales por resolver')
                        ->state(fn () => DB::table('Solicitud_actitudinal')->where('Estado_solicitud', 1)->count())
                        ->size('lg')
                        ->color(fn (int $state) => $state > 0 ? 'warning' : null)
                        ->url(fn () => BandejaSolicitudes::canAccess() ? BandejaSolicitudes::getUrl() : null),
                    TextEntry::make('sin_cierre')
                        ->label('Días lectivos pasados sin cierre')
                        ->state(fn () => count(app(AsistenciaService::class)->diasSinCierre()))
                        ->size('lg')
                        ->color(fn (int $state) => $state > 0 ? 'danger' : null)
                        ->url(fn () => CierresAsistencia::canAccess() ? CierresAsistencia::getUrl() : null),
                ]),
            View::make('filament.graficas.sondeo')
                ->viewData(['segundos' => TiempoReal::activo() ? 300 : 60]),
        ]);
    }

    /**
     * Tarjetas y gráficas de los bimestres elegidos (Neo4j).
     *
     * @return list<Component>
     */
    protected function bimestre(): array
    {
        if ($this->opcionesBimestres() === []) {
            return [
                Callout::make('Aún no hay bimestres de '.now()->year)
                    ->description('Las gráficas aparecen cuando el año académico tenga sus bimestres (Calendario académico > Bimestres por jornada).')
                    ->info(),
            ];
        }

        $datos = $this->graficas();

        if ($datos === null) {
            return [
                Callout::make('No se pudieron cargar las gráficas')
                    ->description($this->errorGraficas.' Los conteos de hoy siguen al día porque salen de MySQL.')
                    ->danger(),
            ];
        }

        $t = $datos['tarjetas'];
        $color = fn (?float $pct, float $bien, float $regular) => match (true) {
            $pct === null => 'gray',
            $pct >= $bien => 'success',
            $pct >= $regular => 'warning',
            default => 'danger',
        };
        $enlace = fn (string $pagina, array $parametros = []) => $pagina::canAccess() ? $pagina::getUrl($parametros) : null;
        $pct = fn (?float $v) => $v === null ? '—' : number_format($v, 1).' %';
        $numero = fn (int|float $v) => number_format($v);

        return [
            Section::make($this->tituloBimestre())
                ->description('Días lectivos de los bimestres elegidos hasta hoy; el día en curso cuenta lo ya registrado. Datos de Neo4j, al día con la última sincronización.')
                ->contained(false)
                ->extraAttributes(self::ATENUAR)
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->components([
                    Stat::make('Asistencia', $pct($t['pctAsistencia']))
                        ->icon('heroicon-o-check-circle')
                        ->description($numero($t['presentes']).' presentes de '.$numero($t['esperados']).' registros')
                        ->color($color($t['pctAsistencia'], 90, 80))
                        ->chart($t['tendenciaAsistencia'])
                        ->extraAttributes(['wire:key' => 'stat-asistencia-'.md5(json_encode($t['tendenciaAsistencia']))])
                        ->url($enlace(AnaliticaAsistencia::class)),
                    Stat::make('Puntualidad', $pct($t['pctPuntualidad']))
                        ->icon('heroicon-o-clock')
                        ->description($numero($t['tardanzas']).' llegadas tarde')
                        ->color($color($t['pctPuntualidad'], 90, 80))
                        ->chart($t['tendenciaPuntualidad'])
                        ->extraAttributes(['wire:key' => 'stat-puntualidad-'.md5(json_encode($t['tendenciaPuntualidad']))])
                        ->url($enlace(AnaliticaAsistencia::class)),
                    Stat::make('Ausencias', $numero($t['ausencias']))
                        ->icon('heroicon-o-x-circle')
                        ->description($pct($t['pctAusencia']).' de los registros')
                        ->descriptionColor($t['pctAusencia'] !== null && $t['pctAusencia'] >= 10 ? 'danger' : 'gray')
                        ->color('danger')
                        ->chart($t['tendenciaAusencias'])
                        ->extraAttributes(['wire:key' => 'stat-ausencias-'.md5(json_encode($t['tendenciaAusencias']))])
                        ->url($enlace(AnaliticaAsistencia::class)),
                    Stat::make('Estudiantes en alerta', $numero($t['enAlerta']))
                        ->icon('heroicon-o-exclamation-triangle')
                        ->description('10 % o más de ausencias, de '.$numero($t['estudiantes']).' estudiantes')
                        ->descriptionColor($t['enAlerta'] > 0 ? 'warning' : 'success')
                        ->url($enlace(AnaliticaAlertas::class)),
                    Stat::make('Incidencias que restan', $numero($t['faltas']))
                        ->icon('heroicon-o-shield-exclamation')
                        ->description($t['graves'] === 1 ? '1 grave' : $numero($t['graves']).' graves')
                        ->descriptionColor($t['graves'] > 0 ? 'danger' : 'gray')
                        ->color('warning')
                        ->chart($t['tendenciaFaltas'])
                        ->extraAttributes(['wire:key' => 'stat-faltas-'.md5(json_encode($t['tendenciaFaltas']))])
                        ->url($enlace(AnaliticaConducta::class, ['ver' => 'incidencias'])),
                    Stat::make('Reconocimientos', $numero($t['reconocimientos']))
                        ->icon('heroicon-o-star')
                        ->description('Aprobados en los bimestres elegidos')
                        ->descriptionColor('success')
                        ->url($enlace(AnaliticaConducta::class, ['ver' => 'incidencias'])),
                    Stat::make('Punteo actitudinal promedio', $t['punteoPromedio'] === null ? '—' : number_format((float) $t['punteoPromedio'], 2))
                        ->icon('heroicon-o-academic-cap')
                        ->description(($t['conPunteoBajo'] === 1 ? '1 estudiante' : $numero($t['conPunteoBajo']).' estudiantes').' con menos de '.$t['punteoBajo'])
                        ->descriptionColor($t['conPunteoBajo'] > 0 ? 'warning' : 'success')
                        ->url($enlace(AnaliticaConducta::class, ['ver' => 'punteo'])),
                    Stat::make('Estudiantes', $numero($t['estudiantes']))
                        ->icon('heroicon-o-user-group')
                        ->description('Inscritos en las jornadas elegidas'),
                ]),
            Grid::make(['default' => 1, 'lg' => 3])->extraAttributes(self::ATENUAR)->components([
                $this->grafica('Asistencia por semana', '% de presentes sobre los registros de cada semana, por jornada.', 'line', $datos['asistencia'], [
                    'scales' => ['y' => ['suggestedMin' => 50, 'suggestedMax' => 100, 'title' => ['display' => true, 'text' => '% asistencia']]],
                ])->columnSpan(['lg' => 2]),
                $this->grafica('Registros por estado', 'Todos los registros de las jornadas y bimestres elegidos.', 'doughnut', $datos['estados'], [
                    'cutout' => '60%',
                ]),
            ]),
            Grid::make(['default' => 1, 'lg' => 2])->extraAttributes(self::ATENUAR)->components([
                $this->grafica('Incidencias aprobadas por semana', 'Las que restan, por gravedad, junto a los reconocimientos.', 'bar', $datos['incidencias'], [
                    'scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true, 'title' => ['display' => true, 'text' => 'Incidencias']]],
                ], 'Sin incidencias aprobadas en estos bimestres'),
                $this->grafica('Secciones con más ausencias', '% de sus registros; las 6 más altas.', 'bar', $datos['secciones'], [
                    'indexAxis' => 'y',
                    'scales' => ['x' => ['title' => ['display' => true, 'text' => '% de registros']]],
                ], 'Ninguna sección con ausencias'),
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  array<string, mixed>  $opciones
     */
    protected function grafica(string $titulo, string $descripcion, string $tipo, array $datos, array $opciones, ?string $vacio = null): View
    {
        return View::make('filament.graficas.grafica')->viewData([
            'titulo' => $titulo,
            'descripcion' => $descripcion,
            'tipo' => $tipo,
            'datos' => $datos,
            'opciones' => $opciones,
            'vacio' => $vacio,
        ]);
    }

    /** @return array<string, mixed>|null null si Neo4j no respondió */
    protected function graficas(): ?array
    {
        if ($this->graficas === null && $this->errorGraficas === null) {
            try {
                $this->graficas = app(GraficasService::class)->panel($this->elegidas('jornadas'), $this->elegidas('bimestres'), $this->alcance());
            } catch (RuntimeException $e) {
                report($e);
                $this->errorGraficas = $e->getMessage();
            }
        }

        return $this->graficas;
    }

    protected function tituloBimestre(): string
    {
        $bimestres = array_values(array_intersect_key($this->opcionesBimestres(), array_flip($this->elegidas('bimestres'))));
        $jornadas = array_values(array_intersect_key($this->opcionesJornadas(), array_flip($this->elegidas('jornadas'))));
        $lista = fn (array $nombres) => count($nombres) > 1
            ? implode(', ', array_slice($nombres, 0, -1)).' y '.end($nombres)
            : ($nombres[0] ?? '');

        return (count($bimestres) === 4 ? 'Todo el año' : $lista($bimestres)).' · '.$lista($jornadas);
    }

    /** @return list<int> valores elegidos en el filtro, como enteros */
    protected function elegidas(string $campo): array
    {
        return array_values(array_map('intval', (array) ($this->filters[$campo] ?? [])));
    }

    /**
     * @param  array<int, string>  $opciones
     * @return list<int>
     */
    protected function validas(mixed $valores, array $opciones): array
    {
        return array_values(array_intersect(array_map('intval', (array) $valores), array_keys($opciones)));
    }

    /** @return array<int, string> */
    protected function opcionesJornadas(): array
    {
        return collect($this->jornadas())->mapWithKeys(fn (Jornada $j) => [(int) $j->ID_jornada => $j->Nombre_jornada])->all();
    }

    /** @return array<int, string> Bimestres del año en curso */
    protected function opcionesBimestres(): array
    {
        return DB::table('Periodo_acad')->where('Anio', now()->year)->orderBy('Unidad')
            ->get(['ID_periodo', 'Unidad'])
            ->mapWithKeys(fn ($b) => [(int) $b->ID_periodo => "Bimestre {$b->Unidad}"])
            ->all();
    }

    /** @return array<int, string> Fechas de cada bimestre en las jornadas elegidas */
    protected function fechasBimestres(): array
    {
        return DB::table('Periodo_jornada')
            ->whereIn('ID_periodo', array_keys($this->opcionesBimestres()))
            ->whereIn('ID_jornada', $this->elegidas('jornadas') ?: [0])
            ->whereNotNull('Fecha_inicio')
            ->groupBy('ID_periodo')
            ->selectRaw('ID_periodo, MIN(Fecha_inicio) AS desde, MAX(Fecha_fin) AS hasta')
            ->get()
            ->mapWithKeys(fn ($f) => [(int) $f->ID_periodo => GraficasService::semana($f->desde).' al '.GraficasService::semana($f->hasta)])
            ->all();
    }

    /**
     * Jornadas con hoy marcado como día lectivo; si ninguna, la primera.
     *
     * @return list<int>
     */
    protected function jornadasDeHoy(): array
    {
        $opciones = array_keys($this->opcionesJornadas());
        $hoy = DB::table('Jornada_dia')
            ->where('Dia_semana', now()->dayOfWeekIso)
            ->where('Activo', 1)
            ->whereIn('ID_jornada', $opciones ?: [0])
            ->orderBy('ID_jornada')
            ->pluck('ID_jornada')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $hoy ?: array_slice($opciones, 0, 1);
    }

    /**
     * El bimestre que contiene hoy en esas jornadas; si hoy cae entre
     * bimestres o en vacaciones, el último que ya empezó; si ninguno, el primero.
     *
     * @param  list<int>  $jornadas
     * @return list<int>
     */
    protected function bimestreActual(array $jornadas): array
    {
        $opciones = array_keys($this->opcionesBimestres());
        $hoy = now()->toDateString();
        $fechas = DB::table('Periodo_jornada')
            ->whereIn('ID_periodo', $opciones ?: [0])
            ->whereIn('ID_jornada', $jornadas ?: [0])
            ->whereNotNull('Fecha_inicio')
            ->where('Fecha_inicio', '<=', $hoy)
            ->orderByRaw('Fecha_fin >= ? DESC', [$hoy])
            ->orderByDesc('Fecha_inicio')
            ->value('ID_periodo');

        return $fechas ? [(int) $fechas] : array_slice($opciones, 0, 1);
    }

    protected function tarjeta(Jornada $jornada): Component
    {
        $estado = app(AsistenciaService::class)->estadoDia($jornada, now()->toDateString());
        $conteo = $this->conteos()[$jornada->ID_jornada] ?? ['inscritos' => 0, 'presentes' => 0, 'tardes' => 0, 'ausentes' => 0, 'suspendidos' => 0, 'sin_registro' => 0];

        $entrada = fn (string $clave, string $etiqueta, ?string $color = null) => TextEntry::make("j{$jornada->ID_jornada}_{$clave}")
            ->label($etiqueta)
            ->state($conteo[$clave])
            ->size('lg')
            ->color($color);

        return Section::make($jornada->Nombre_jornada)
            ->description($estado['texto'].($estado['motivo'] ? ": {$estado['motivo']}" : ''))
            ->icon(match ($estado['clave']) {
                'no_lectivo' => 'heroicon-o-no-symbol',
                'cerrado' => 'heroicon-o-lock-closed',
                'en_registro' => 'heroicon-o-play-circle',
                default => 'heroicon-o-clock',
            })
            ->iconColor(match ($estado['clave']) {
                'en_registro' => 'success',
                'terminada' => 'warning',
                default => 'gray',
            })
            ->columns(['default' => 3, 'sm' => $conteo['suspendidos'] > 0 ? 6 : 5])
            ->components(array_values(array_filter([
                $entrada('inscritos', 'Inscritos'),
                $entrada('presentes', 'Presentes', 'success'),
                $entrada('tardes', 'Tardes', 'warning'),
                $entrada('ausentes', 'Ausentes', 'danger'),
                // Solo aparece si hay alguien suspendido o con permiso hoy; no cuentan como ausentes ni como sin registro.
                $conteo['suspendidos'] > 0 ? $entrada('suspendidos', 'Suspendidos o con permiso', 'suspendido') : null,
                $entrada('sin_registro', 'Sin registro', $conteo['sin_registro'] > 0 && $estado['clave'] !== 'no_lectivo' ? 'gray' : null),
            ])));
    }

    /** @return list<Jornada> Con días hábiles; al docente, solo las de sus secciones. */
    protected function jornadas(): array
    {
        $secciones = $this->alcance();

        return Jornada::query()
            ->whereHas('dias', fn ($q) => $q->where('Activo', 1))
            ->when($secciones !== null, fn ($q) => $q->whereIn('ID_jornada', DB::table('Grado_seccion')->select('ID_jornada')->whereIn('ID_gradoseccion', $secciones ?: [0])))
            ->orderBy('ID_jornada')
            ->get()
            ->all();
    }

    /** @return array<int, array{inscritos: int, presentes: int, tardes: int, ausentes: int, suspendidos: int, sin_registro: int}> */
    protected function conteos(): array
    {
        return $this->conteos ??= app(AsistenciaService::class)->conteosPorJornada(now()->toDateString(), $this->alcance());
    }

    /** @return list<array<string, mixed>> */
    protected function sinCaptura(): array
    {
        return app(AsistenciaService::class)->seccionesSinCaptura(now()->toDateString(), $this->alcance());
    }

    /** @return list<int>|null null = todas las secciones. */
    protected function alcance(): ?array
    {
        $usuario = User::actual();

        return Alcance::veTodo($usuario) ? null : Alcance::seccionesDocente($usuario);
    }
}
