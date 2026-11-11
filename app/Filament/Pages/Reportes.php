<?php

namespace App\Filament\Pages;

use App\Enums\Rol;
use App\Models\Carrera;
use App\Models\Jornada;
use App\Models\User;
use App\Services\ActitudinalService;
use App\Services\AnaliticaService;
use App\Services\ReportesService;
use App\Services\SincronizacionNeo4jService;
use App\Support\Alcance;
use App\Support\EncabezadoReporte;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Reportes > Exportar reportes: elige qué incluir (asistencia, actitudinal
 * y gráficas), por qué agrupar (estudiante, sección, nivel o carrera) y
 * los filtros, y abre el reporte en otra pestaña para imprimirlo o
 * descargarlo en PDF. Las gráficas salen de Neo4j y solo se pueden pedir si
 * Neo4j responde. Aquí también se cambia el encabezado de los reportes
 * (nombre del colegio, texto y logo).
 */
class Reportes extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Reportes';

    protected static ?string $navigationLabel = 'Exportar reportes';

    protected static ?string $title = 'Exportar reportes';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'reportes';

    /** Roles que cambian el encabezado de los reportes. */
    public const ROLES_ENCABEZADO = [Rol::Superadmin, Rol::Administrador, Rol::Direccion];

    /** @var array<string, mixed> */
    public array $datos = [];

    /** @var array<string, mixed> */
    public array $encabezado = [];

    /** Por qué no se pueden pedir gráficas (Neo4j no responde), o null. */
    #[Locked]
    public ?string $errorNeo4j = null;

    public static function canAccess(): bool
    {
        $usuario = User::actual();

        return Alcance::veTodo($usuario) || Alcance::seccionesDocente($usuario) !== [];
    }

    public static function puedeEditarEncabezado(): bool
    {
        return Alcance::tieneRol(User::actual(), self::ROLES_ENCABEZADO);
    }

    /** Secciones que ve el usuario: null = todas. @return list<int>|null */
    public static function alcance(): ?array
    {
        $usuario = User::actual();

        return Alcance::veTodo($usuario) ? null : Alcance::seccionesDocente($usuario);
    }

    public function mount(): void
    {
        $this->errorNeo4j = app(SincronizacionNeo4jService::class)->errorConexion();

        $this->getSchema('formulario')->fill([
            'tipo' => 'SECCION',
            'contenido' => ['asistencia', 'actitudinal'],
            'porBimestre' => false,
            'anio' => (int) (array_key_first(app(AnaliticaService::class)->anios()) ?? now()->year),
            'idPeriodo' => null,
            'idJornada' => null,
            'niveles' => [],
            'carreras' => [],
            'secciones' => [],
            'estudiantes' => [],
        ]);

        $encabezado = EncabezadoReporte::datos();
        $this->getSchema('formEncabezado')->fill($encabezado);
    }

    public function getSubheading(): ?string
    {
        return 'Elija qué incluir y para quiénes; el reporte se abre en otra pestaña, listo para imprimir o descargar en PDF, o se descarga en Excel.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generar')
                ->label('Generar reporte')
                ->icon('heroicon-o-document-chart-bar')
                ->disabled(fn () => ! $this->puedeGenerar())
                ->tooltip(fn () => $this->puedeGenerar() ? null : 'Elija al menos asistencia o control actitudinal.')
                ->url(fn () => $this->puedeGenerar() ? route('filament.admin.reportes.vista', $this->consulta()) : null, shouldOpenInNewTab: true),
            Action::make('excel')
                ->label('Descargar Excel')
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->disabled(fn () => ! $this->puedeGenerar())
                ->url(fn () => $this->puedeGenerar() ? route('filament.admin.reportes.excel', $this->consulta()) : null)
                // Es una descarga: la página no cambia, así que no debe mostrarse el indicador de carga.
                ->extraAttributes(['download' => true]),
        ];
    }

    protected function puedeGenerar(): bool
    {
        $contenido = (array) ($this->datos['contenido'] ?? []);

        return in_array('asistencia', $contenido, true) || in_array('actitudinal', $contenido, true);
    }

    /** @return array<string, mixed> parámetros de la URL del reporte */
    public function consulta(): array
    {
        $d = $this->datos;
        $contenido = (array) ($d['contenido'] ?? []);

        if ($this->errorNeo4j !== null) {
            $contenido = array_values(array_diff($contenido, ['graficas']));
        }

        return array_filter([
            'tipo' => $d['tipo'] ?? 'SECCION',
            'anio' => $d['anio'] ?? null,
            'idPeriodo' => $d['idPeriodo'] ?? null,
            'idJornada' => $d['idJornada'] ?? null,
            'niveles' => array_values((array) ($d['niveles'] ?? [])),
            'carreras' => array_values((array) ($d['carreras'] ?? [])),
            'secciones' => array_values((array) ($d['secciones'] ?? [])),
            'estudiantes' => ($d['tipo'] ?? null) === 'ESTUDIANTE' ? array_values((array) ($d['estudiantes'] ?? [])) : [],
            'porBimestre' => ! empty($d['porBimestre']) ? 1 : null,
            'contenido' => $contenido,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    public function formulario(Schema $schema): Schema
    {
        $analitica = app(AnaliticaService::class);
        $alcance = self::alcance();
        $limpiar = fn (string ...$campos) => fn (Set $set) => array_map(fn ($c) => $set($c, []), $campos);

        return $schema
            ->statePath('datos')
            ->components([
                Section::make('Qué incluir')
                    ->columns(['default' => 1, 'md' => 3])
                    ->components([
                        Select::make('tipo')
                            ->label('Reporte por')
                            ->options(fn () => $alcance === null ? ReportesService::TIPOS : array_intersect_key(ReportesService::TIPOS, array_flip(ReportesService::TIPOS_DOCENTE)))
                            ->helperText(fn (Get $get) => $get('tipo') === 'ESTUDIANTE' ? 'Una fila por estudiante, separados por sección.' : 'Una fila por cada grupo, con el total al final.')
                            ->selectablePlaceholder(false)
                            ->required()
                            ->live(),
                        CheckboxList::make('contenido')
                            ->label('Contenido')
                            ->options([
                                'asistencia' => 'Asistencia',
                                'actitudinal' => 'Control actitudinal',
                                'graficas' => 'Gráficas',
                            ])
                            ->descriptions([
                                'graficas' => $this->errorNeo4j === null ? 'Desde Neo4j.' : 'No disponible: Neo4j no responde.',
                            ])
                            ->disableOptionWhen(fn (string $value) => $value === 'graficas' && $this->errorNeo4j !== null)
                            ->live(),
                        Toggle::make('porBimestre')
                            ->label('Desglosar por bimestre')
                            ->helperText('Una fila por bimestre en lugar del total del periodo.')
                            ->live(),
                    ]),
                Callout::make('Las gráficas necesitan Neo4j')
                    ->description(fn () => 'Para incluirlas, Neo4j tiene que estar funcionando y sincronizado. Ahora responde: '.$this->errorNeo4j.(SincronizacionNeo4j::canAccess() ? ' Revíselo en Administración > Sincronización Neo4j y vuelva a abrir esta página.' : ' Avise a un administrador.'))
                    ->warning()
                    ->visible(fn () => $this->errorNeo4j !== null),
                Section::make('Para quiénes')
                    ->description('Deje vacía una lista para incluir todos. Puede elegir varios valores en cada una.')
                    ->columns(['default' => 1, 'md' => 3])
                    ->components([
                        Select::make('anio')->label('Año')
                            ->options(fn () => $analitica->anios() ?: [(int) now()->year => (int) now()->year])
                            ->selectablePlaceholder(false)
                            ->live()
                            ->afterStateUpdated(function (Set $set) {
                                $set('idPeriodo', null);
                                $set('secciones', []);
                            }),
                        Select::make('idPeriodo')->label('Bimestre')
                            ->options(fn (Get $get) => app(ActitudinalService::class)->bimestres((int) $get('anio')))
                            ->placeholder('Todo el año')
                            ->live(),
                        Select::make('idJornada')->label('Jornada')
                            ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all())
                            ->placeholder('Todas')
                            ->live()
                            ->afterStateUpdated($limpiar('secciones')),
                        Select::make('niveles')->label('Niveles académicos')
                            ->multiple()
                            ->options(fn () => DB::table('Nivel_academico')->orderBy('ID_nivel')->pluck('Nombre_nivel', 'ID_nivel')->all())
                            ->placeholder('Todos')
                            ->live()
                            ->afterStateUpdated($limpiar('secciones')),
                        Select::make('carreras')->label('Carreras')
                            ->multiple()
                            ->options(fn () => Carrera::query()->orderBy('Nombre_carrera')->pluck('Nombre_carrera', 'ID_carrera')->all())
                            ->placeholder('Todas')
                            ->helperText('Solo Diversificado tiene carrera.')
                            ->live()
                            ->afterStateUpdated($limpiar('secciones')),
                        Select::make('secciones')->label('Secciones')
                            ->multiple()
                            ->searchable()
                            ->options(fn (Get $get) => $this->opcionesSecciones((int) $get('anio'), $get('idJornada') ? (int) $get('idJornada') : null, (array) $get('niveles'), (array) $get('carreras')))
                            ->placeholder($alcance === null ? 'Todas' : 'Todas las suyas')
                            ->live(),
                        Select::make('estudiantes')->label('Estudiantes')
                            ->multiple()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => $analitica->buscarEstudiantes($search))
                            ->getOptionLabelsUsing(fn (array $values) => array_filter(array_combine($values, array_map(fn ($v) => $analitica->nombreEstudiante((int) $v), $values))))
                            ->placeholder('Todos los de las secciones elegidas')
                            ->visible(fn (Get $get) => $get('tipo') === 'ESTUDIANTE')
                            ->live()
                            ->columnSpan(['md' => 3]),
                    ]),
            ]);
    }

    /** @return array<int, string> */
    protected function opcionesSecciones(int $anio, ?int $idJornada, array $niveles, array $carreras): array
    {
        $alcance = self::alcance();

        return DB::table('Grado_seccion as gs')
            ->join('Jornada as j', 'j.ID_jornada', '=', 'gs.ID_jornada')
            ->where('gs.Anio', $anio)
            ->when($idJornada, fn ($q) => $q->where('gs.ID_jornada', $idJornada))
            ->when($niveles !== [], fn ($q) => $q->whereIn('gs.ID_nivel', $niveles))
            ->when($carreras !== [], fn ($q) => $q->whereIn('gs.ID_carrera', $carreras))
            ->when($alcance !== null, fn ($q) => $q->whereIn('gs.ID_gradoseccion', $alcance ?: [0]))
            ->orderBy('gs.ID_nivel')->orderBy('gs.Grado')->orderBy('gs.Seccion')->orderBy('gs.ID_jornada')
            ->selectRaw("gs.ID_gradoseccion, CONCAT(fn_texto_grado_seccion(gs.ID_gradoseccion), ' · ', j.Nombre_jornada) AS texto")
            ->pluck('texto', 'ID_gradoseccion')
            ->all();
    }

    public function formEncabezado(Schema $schema): Schema
    {
        return $schema
            ->statePath('encabezado')
            ->components([
                Section::make('Encabezado de los reportes')
                    ->description('Va arriba de cada reporte. Se guarda para los siguientes; el logo queda en public/img/reportes.')
                    ->collapsible()
                    ->collapsed()
                    ->columns(['default' => 1, 'md' => 3])
                    ->components([
                        TextInput::make('nombre')
                            ->label('Nombre del colegio')
                            ->required()
                            ->maxLength(150)
                            ->columnSpan(['md' => 2]),
                        FileUpload::make('logo')
                            ->label('Logo')
                            ->image()
                            ->disk(EncabezadoReporte::DISCO)
                            ->visibility('public')
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml'])
                            ->maxSize(2048)
                            ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file) => 'logo-'.now()->format('YmdHis').'.'.($file->guessExtension() ?: 'png'))
                            ->helperText('PNG, JPG, WebP o SVG de hasta 2 MB. Mejor con fondo transparente.')
                            ->columnSpan(['md' => 1])
                            ->extraAttributes(['class' => 'max-w-xs']),
                        Textarea::make('texto')
                            ->label('Texto debajo del nombre')
                            ->helperText('Dirección, teléfono, correo… Cada línea se muestra en su propio renglón.')
                            ->rows(4)
                            ->maxLength(600)
                            ->columnSpan(['md' => 2]),
                        Actions::make([
                            Action::make('guardarEncabezado')
                                ->label('Guardar encabezado')
                                ->icon('heroicon-o-check')
                                ->action(fn () => $this->guardarEncabezado()),
                            Action::make('restablecerEncabezado')
                                ->label('Volver al texto precargado')
                                ->color('gray')
                                ->requiresConfirmation()
                                ->modalDescription('El nombre y el texto vuelven a los de ejemplo y se quita el logo.')
                                ->action(function () {
                                    EncabezadoReporte::guardar(EncabezadoReporte::PREDETERMINADO['nombre'], EncabezadoReporte::PREDETERMINADO['texto'], null);
                                    $this->getSchema('formEncabezado')->fill(EncabezadoReporte::datos());
                                    Notification::make()->title('Encabezado restablecido')->success()->send();
                                }),
                        ])->columnSpanFull(),
                    ]),
            ]);
    }

    public function guardarEncabezado(): void
    {
        abort_unless(self::puedeEditarEncabezado(), 403);

        $estado = $this->getSchema('formEncabezado')->getState();
        $logo = $estado['logo'] ?? null;
        $logo = is_array($logo) ? (array_values($logo)[0] ?? null) : $logo;

        EncabezadoReporte::guardar((string) $estado['nombre'], (string) ($estado['texto'] ?? ''), $logo ? basename((string) $logo) : null);
        $this->getSchema('formEncabezado')->fill(EncabezadoReporte::datos());

        Notification::make()->title('Encabezado guardado')->body('Se usará en los próximos reportes.')->success()->send();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('formulario'),
            EmbeddedSchema::make('formEncabezado')->visible(fn () => self::puedeEditarEncabezado()),
        ]);
    }
}
