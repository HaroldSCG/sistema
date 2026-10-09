<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcedimientoException;
use App\Models\Estudiante;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Estudiantes > Inscripción masiva: una jornada y una de sus secciones,
 * una fecha y varios estudiantes. Llama sp_inscribir_estudiante uno por
 * uno, así que un error con un estudiante no detiene a los demás, y muestra
 * el resultado de cada uno. Los que no se inscribieron quedan seleccionados
 * para reintentar.
 */
class InscripcionMasiva extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Personas';

    protected static ?string $navigationLabel = 'Inscripción masiva';

    protected static ?string $title = 'Inscripción masiva';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'inscripcion-masiva';

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** @var list<array{Codigo: string, Estudiante: string, Resultado: string, Detalle: ?string, Inscrito: bool}> */
    public array $resultados = [];

    public static function canAccess(): bool
    {
        return Alcance::tieneRol(auth()->user(), Alcance::ROLES_MATRICULA);
    }

    public function mount(): void
    {
        $this->form->fill(['fecha' => now()->toDateString(), 'estudiantes' => []]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Destino')
                    ->columns(2)
                    ->components([
                        Select::make('jornada')
                            ->label('Jornada')
                            ->options(fn () => app(SeccionesService::class)->jornadasConSecciones())
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('seccion', null)),
                        Select::make('seccion')
                            ->label('Sección')
                            ->options(fn (Get $get) => filled($get('jornada'))
                                ? app(SeccionesService::class)->opciones(jornada: (int) $get('jornada'))
                                : [])
                            ->placeholder(fn (Get $get) => filled($get('jornada')) ? 'Elija la sección' : 'Elija primero la jornada')
                            ->disabled(fn (Get $get) => blank($get('jornada')))
                            ->searchable()
                            ->required(),
                        DatePicker::make('fecha')
                            ->label('Fecha de inicio')
                            ->helperText('Debe estar dentro del año de la sección.')
                            ->required(),
                        TextInput::make('observacion')
                            ->label('Observación')
                            ->helperText('Se guarda igual para todos.')
                            ->maxLength(255),
                    ]),
                Section::make('Estudiantes')
                    ->components([
                        Select::make('origen')
                            ->label('Traer los estudiantes de otra sección')
                            ->helperText('Opcional. Agrega a los activos que terminaron o siguen en esa sección, por ejemplo la del año anterior.')
                            ->options(fn () => app(SeccionesService::class)->opciones((int) now()->year - 1)
                                + app(SeccionesService::class)->opciones())
                            ->searchable()
                            ->live()
                            ->dehydrated(false)
                            ->afterStateUpdated(function (?string $state, Get $get, Set $set) {
                                if (blank($state)) {
                                    return;
                                }

                                $set('estudiantes', array_values(array_unique([
                                    ...array_map('intval', $get('estudiantes') ?? []),
                                    ...self::estudiantesDeSeccion((int) $state),
                                ])));
                                $set('origen', null);
                            }),
                        Select::make('estudiantes')
                            ->label('Estudiantes')
                            ->helperText('Solo estudiantes activos. Busque por código, nombre o apellido.')
                            ->multiple()
                            ->searchable()
                            ->required()
                            ->getSearchResultsUsing(fn (string $search) => self::etiquetas(
                                Estudiante::query()
                                    ->where('Estado', 1)
                                    ->where(fn (Builder $q) => $q
                                        ->where('Codigo_personal', 'like', "%{$search}%")
                                        ->orWhere('Nombre', 'like', "%{$search}%")
                                        ->orWhere('Apellido', 'like', "%{$search}%"))
                                    ->limit(50),
                            ))
                            ->getOptionLabelsUsing(fn (array $values) => self::etiquetas(
                                Estudiante::query()->whereIn('ID_estudiante', $values),
                            )),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
            Actions::make([
                Action::make('inscribir')
                    ->label('Inscribir seleccionados')
                    ->icon('heroicon-o-user-plus')
                    ->requiresConfirmation()
                    ->modalHeading('Inscribir estudiantes')
                    ->modalDescription(fn () => 'Se inscribirá a '.count($this->data['estudiantes'] ?? []).' estudiantes en '
                        .(app(SeccionesService::class)->opciones()[$this->data['seccion'] ?? 0] ?? 'la sección elegida').'.')
                    ->modalSubmitActionLabel('Inscribir')
                    ->action(fn () => $this->inscribir()),
            ])->key('acciones'),
            Section::make('Resultado')
                ->visible(fn () => $this->resultados !== [])
                ->components([
                    RepeatableEntry::make('resultados')
                        ->hiddenLabel()
                        ->state(fn () => $this->resultados)
                        ->table([
                            TableColumn::make('Código'),
                            TableColumn::make('Estudiante'),
                            TableColumn::make('Resultado'),
                            TableColumn::make('Detalle'),
                        ])
                        ->schema([
                            TextEntry::make('Codigo'),
                            TextEntry::make('Estudiante'),
                            TextEntry::make('Resultado')
                                ->badge()
                                ->color(fn (string $state) => $state === 'No inscrito' ? 'danger' : 'success'),
                            TextEntry::make('Detalle')->placeholder('—'),
                        ]),
                ]),
        ]);
    }

    protected function inscribir(): void
    {
        $datos = $this->form->getState();
        $sp = app(ProcedimientosService::class);

        $estudiantes = Estudiante::query()
            ->whereIn('ID_estudiante', $datos['estudiantes'])
            ->orderBy('Apellido')
            ->orderBy('Nombre')
            ->get();

        $this->resultados = [];
        $pendientes = [];

        foreach ($estudiantes as $estudiante) {
            $fila = [
                'Codigo' => $estudiante->Codigo_personal,
                'Estudiante' => "{$estudiante->Apellido}, {$estudiante->Nombre}",
            ];

            try {
                $inscripcion = $sp->inscribirEstudiante(
                    $estudiante->ID_estudiante, (int) $datos['seccion'], $datos['fecha'], ($datos['observacion'] ?? null) ?: null,
                )[0] ?? [];

                $this->resultados[] = $fila + [
                    'Resultado' => ($inscripcion['Tipo_ingreso'] ?? '') === 'REINGRESO' ? 'Reingreso' : 'Inscrito',
                    'Detalle' => $inscripcion['Grado_seccion_texto'] ?? null,
                    'Inscrito' => true,
                ];
            } catch (ProcedimientoException $e) {
                $pendientes[] = $estudiante->ID_estudiante;
                $this->resultados[] = $fila + [
                    'Resultado' => 'No inscrito',
                    'Detalle' => $e->getMessage(),
                    'Inscrito' => false,
                ];
            }
        }

        $this->data['estudiantes'] = $pendientes;

        $inscritos = count($this->resultados) - count($pendientes);

        Notification::make()
            ->title("{$inscritos} de ".count($this->resultados).' estudiantes inscritos')
            ->body($pendientes === [] ? null : 'Los que no se inscribieron siguen seleccionados; revise el detalle de cada uno.')
            ->status($pendientes === [] ? 'success' : 'warning')
            ->send();
    }

    /**
     * Activos cuya inscripción en la sección sigue abierta o terminó por
     * fin de ciclo: los que pasan de grado. Los retirados o trasladados no.
     *
     * @return list<int>
     */
    public static function estudiantesDeSeccion(int $idSeccion): array
    {
        return DB::table('Historial_estudiante as h')
            ->join('Estudiante as e', 'e.ID_estudiante', '=', 'h.ID_estudiante')
            ->where('h.ID_gradoseccion', $idSeccion)
            ->where('e.Estado', 1)
            ->where(fn ($q) => $q->whereNull('h.Tipo_salida')->orWhere('h.Tipo_salida', 'FIN_CICLO'))
            ->distinct()
            ->pluck('h.ID_estudiante')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return array<int, string> */
    private static function etiquetas(Builder $query): array
    {
        return $query
            ->orderBy('Apellido')
            ->orderBy('Nombre')
            ->get()
            ->mapWithKeys(fn (Estudiante $e) => [$e->ID_estudiante => "{$e->Codigo_personal} · {$e->Apellido}, {$e->Nombre}"])
            ->all();
    }
}
