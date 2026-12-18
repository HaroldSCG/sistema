<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcedimientoException;
use App\Filament\Resources\CategoriaIncidenciaResource;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Models\Estudiante;
use App\Models\SolicitudActitudinal;
use App\Models\User;
use App\Services\ActitudinalService;
use App\Services\ProcedimientosService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * Control actitudinal > Nueva incidencia: solicitud de cambio de punteo →
 * sp_solicitar_incidencia_actitudinal. Queda pendiente hasta que alguien de
 * el permiso Incidencia la resuelva en la Bandeja. Muestra el punteo del
 * bimestre y advierte si al aprobarla saldría de 0–10. El docente guía
 * solo puede solicitarla para estudiantes de sus secciones.
 */
class NuevaIncidencia extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Control actitudinal';

    protected static ?string $navigationLabel = 'Nueva incidencia';

    protected static ?string $title = 'Nueva incidencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-plus-circle';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'nueva-incidencia';

    /** Estudiante con el que se abre la página, por ejemplo desde su ficha. */
    #[Url]
    public ?int $estudiante = null;

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** @var array{clave: string, valor: ?array}|null */
    protected ?array $situacion = null;

    public static function canAccess(): bool
    {
        return Alcance::solicitaIncidencias(User::actual());
    }

    public function mount(): void
    {
        $this->form->fill([
            'estudiante' => $this->estudiante && $this->estudiantes()->whereKey($this->estudiante)->exists() ? $this->estudiante : null,
            'fecha' => now()->toDateString(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(2)
            ->components([
                Select::make('estudiante')
                    ->label('Estudiante')
                    ->searchable()
                    ->required()
                    ->live()
                    ->getSearchResultsUsing(fn (string $search) => $this->etiquetas($this->estudiantes()
                        ->where(fn (Builder $q) => $q
                            ->where('Codigo_personal', 'like', "%{$search}%")
                            ->orWhere('Nombre', 'like', "%{$search}%")
                            ->orWhere('Apellido', 'like', "%{$search}%"))
                        ->limit(50)))
                    ->getOptionLabelUsing(fn ($value) => $this->etiquetas(Estudiante::query()->whereKey($value))[$value] ?? null)
                    ->helperText(fn () => Alcance::seccionesIncidencia(User::actual()) === null
                        ? 'Busque por código, nombre o apellido.'
                        : 'Solo estudiantes de sus secciones.')
                    ->columnSpanFull(),
                Select::make('categoria')
                    ->label('Categoría')
                    ->options(fn () => $this->opcionesCategoria())
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set) {
                        $categoria = $this->categoria($state);
                        $set('puntos', $categoria && $categoria->Puntos_min === $categoria->Puntos_max ? $categoria->Puntos_min : null);
                    }),
                DatePicker::make('fecha')
                    ->label('Fecha de la incidencia')
                    ->maxDate(now()->toDateString())
                    ->required()
                    ->live(),
                TextInput::make('puntos')
                    ->label('Puntos')
                    ->numeric()
                    ->step(0.25)
                    ->required()
                    ->minValue(fn (Get $get) => $this->categoria($get('categoria'))?->Puntos_min)
                    ->maxValue(fn (Get $get) => $this->categoria($get('categoria'))?->Puntos_max)
                    ->readOnly(fn (Get $get) => $this->esFija($get('categoria')))
                    ->helperText(fn (Get $get) => match (true) {
                        ! $this->categoria($get('categoria')) => 'Elija primero la categoría.',
                        $this->esFija($get('categoria')) => 'Puntos fijos de la categoría.',
                        default => 'Entre '.$this->categoria($get('categoria'))->Puntos_min.' y '.$this->categoria($get('categoria'))->Puntos_max.'.',
                    })
                    ->live(onBlur: true),
                Textarea::make('descripcion')
                    ->label('Descripción')
                    ->required()
                    ->maxLength(500)
                    ->rows(3)
                    ->columnSpanFull(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])->schema([
                Section::make('Solicitud')
                    ->description('Queda pendiente hasta que Dirección o Administración la apruebe; solo entonces cambia el punteo.')
                    ->columnSpan(['lg' => 2])
                    ->components([
                        EmbeddedSchema::make('form'),
                    ]),
                Section::make('Punteo del bimestre')
                    ->columnSpan(['lg' => 1])
                    ->components($this->panelPunteo()),
            ]),
            Actions::make([
                Action::make('enviar')
                    ->label('Enviar solicitud')
                    ->icon('heroicon-o-paper-airplane')
                    ->action(fn () => $this->enviar()),
            ])->key('acciones'),
            EmbeddedTable::make(),
        ]);
    }

    /** @return list<Component> */
    protected function panelPunteo(): array
    {
        $s = fn () => $this->situacion();

        return [
            TextEntry::make('sin_datos')
                ->hiddenLabel()
                ->state('Elija un estudiante y la fecha para ver su punteo.')
                ->color('gray')
                ->visible(fn () => blank($this->data['estudiante'] ?? null) || blank($this->data['fecha'] ?? null)),
            Callout::make('Sin inscripción vigente en esa fecha')
                ->description('El estudiante no estaba inscrito en ninguna sección ese día; la base no aceptará la solicitud.')
                ->warning()
                ->visible(fn () => $this->hayConsulta() && $s() === null),
            Callout::make('La fecha no está en un bimestre configurado')
                ->description('Configure los bimestres de su jornada en Calendario académico.')
                ->warning()
                ->visible(fn () => $s() !== null && $s()['ID_periodo'] === null),
            TextEntry::make('seccion')
                ->label('Sección ese día')
                ->state(fn () => $s()['Seccion'] ?? null)
                ->visible(fn () => $s() !== null),
            Grid::make(2)
                ->visible(fn () => filled($s()['ID_periodo'] ?? null))
                ->schema([
                    TextEntry::make('bimestre')
                        ->label('Bimestre')
                        ->state(fn () => $s()['Bimestre'] ?? null),
                    TextEntry::make('punteo')
                        ->label('Punteo actual')
                        ->state(fn () => ActitudinalService::formato($s()['Punteo'] ?? 10))
                        ->size('lg')
                        ->weight('bold'),
                    TextEntry::make('pendientes')
                        ->label('Pendientes de resolver')
                        ->state(fn () => ($s()['Pendientes'] ?? 0) === 0
                            ? 'Ninguna'
                            : $s()['Pendientes'].' ('.ActitudinalService::formato($s()['Pendiente_neto'], true).')'),
                    TextEntry::make('quedaria')
                        ->label('Si se aprueba')
                        ->state(fn () => $this->quedaria() === null ? '—' : ActitudinalService::formato($this->quedaria()))
                        ->size('lg')
                        ->weight('bold')
                        ->color(fn () => $this->fueraDeRango($this->quedaria()) ? 'danger' : null),
                ]),
            Callout::make(fn () => 'Al aprobarla quedaría en '.ActitudinalService::formato((float) $this->quedaria()))
                ->description('La aprobación será rechazada: el punteo debe quedar entre 0 y 10. Use menos puntos.')
                ->danger()
                ->visible(fn () => $this->fueraDeRango($this->quedaria())),
            Callout::make(fn () => 'Con las pendientes quedaría en '.ActitudinalService::formato((float) $this->quedaria() + ($s()['Pendiente_neto'] ?? 0)))
                ->description('Si se aprueban primero las pendientes, esta ya no cabrá entre 0 y 10.')
                ->warning()
                ->visible(fn () => $this->quedaria() !== null
                    && ! $this->fueraDeRango($this->quedaria())
                    && $this->fueraDeRango($this->quedaria() + ($s()['Pendiente_neto'] ?? 0))),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Mis solicitudes')
            ->query(fn () => SolicitudActitudinal::query()
                ->join('Estudiante as e', 'e.ID_estudiante', '=', 'Solicitud_actitudinal.ID_estudiante')
                ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 'Solicitud_actitudinal.ID_categoria')
                ->where('Solicitud_actitudinal.Usuario_solicitante', mb_strtolower((string) User::actual()?->email))
                ->select('Solicitud_actitudinal.*', 'e.Codigo_personal', 'e.Nombre', 'e.Apellido', 'c.Nombre_categoria', 'c.Tipo_movimiento'))
            ->defaultSort('Solicitud_actitudinal.Fecha_solicitud', 'desc')
            ->paginated([10, 25])
            ->emptyStateHeading('Aún no ha enviado solicitudes')
            ->emptyStateIcon('heroicon-o-inbox')
            ->columns([
                TextColumn::make('Fecha_incidencia')->label('Fecha')->date('d/m/Y'),
                TextColumn::make('Apellido')
                    ->label('Estudiante')
                    ->formatStateUsing(fn (SolicitudActitudinal $record) => "{$record->Apellido}, {$record->Nombre}")
                    ->description(fn (SolicitudActitudinal $record) => $record->Codigo_personal),
                TextColumn::make('Nombre_categoria')->label('Categoría')->wrap(),
                TextColumn::make('Puntos')
                    ->state(fn (SolicitudActitudinal $record) => ActitudinalService::formato(ActitudinalService::conSigno($record->Tipo_movimiento, $record->Puntos), true))
                    ->color(fn (SolicitudActitudinal $record) => $record->Tipo_movimiento === 'SUMA' ? 'success' : 'danger'),
                TextColumn::make('Estado_solicitud')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => BandejaSolicitudes::ESTADOS[$state] ?? $state)
                    ->color(fn (int $state) => BandejaSolicitudes::color($state)),
                TextColumn::make('Comentario_resolucion')->label('Comentario')->placeholder('—')->wrap(),
            ]);
    }

    protected function enviar(): void
    {
        $datos = $this->form->getState();
        $idEstudiante = (int) $datos['estudiante'];
        $situacion = app(ActitudinalService::class)->situacion($idEstudiante, $datos['fecha']);
        $secciones = Alcance::seccionesIncidencia(User::actual());

        if ($secciones !== null && ! in_array($situacion['ID_gradoseccion'] ?? 0, $secciones, true)) {
            Notification::make()
                ->title('No se pudo enviar')
                ->body('Solo puede registrar incidencias de estudiantes que ese día estaban en sus secciones.')
                ->danger()
                ->send();

            return;
        }

        try {
            app(ProcedimientosService::class)->solicitarIncidenciaActitudinal(
                $idEstudiante, (int) $datos['categoria'], (string) $datos['puntos'], $datos['fecha'], $datos['descripcion'],
            );
        } catch (ProcedimientoException $e) {
            $e->notificar();

            return;
        }

        Notification::make()
            ->title('Solicitud enviada')
            ->body('Queda pendiente de aprobación.')
            ->success()
            ->send();

        $this->situacion = null;
        $this->form->fill(['estudiante' => $idEstudiante, 'fecha' => $datos['fecha']]);
    }

    /** Activos inscritos este año o el anterior; al docente, solo de sus secciones. */
    protected function estudiantes(): Builder
    {
        $secciones = Alcance::seccionesIncidencia(User::actual());

        return Estudiante::query()
            ->where('Estado', 1)
            ->whereExists(fn ($q) => $q->from('Historial_estudiante as h')
                ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
                ->whereColumn('h.ID_estudiante', 'Estudiante.ID_estudiante')
                ->where('gs.Anio', '>=', now()->year - 1)
                ->when($secciones !== null, fn ($q) => $q->whereIn('h.ID_gradoseccion', $secciones ?: [0])));
    }

    /** @return array<int, string> */
    protected function etiquetas(Builder $query): array
    {
        return $query
            ->orderBy('Apellido')
            ->orderBy('Nombre')
            ->get()
            ->mapWithKeys(fn (Estudiante $e) => [$e->ID_estudiante => "{$e->Codigo_personal} · {$e->Apellido}, {$e->Nombre}"])
            ->all();
    }

    /** @return array<string, array<int, string>> Activas, agrupadas por severidad. */
    protected function opcionesCategoria(): array
    {
        return CategoriaIncidenciaActitudinal::query()
            ->where('Estado', 1)
            ->orderByRaw("FIELD(Nivel_severidad, 'RECONOCIMIENTO', 'MENOR', 'MODERADA', 'GRAVE')")
            ->orderBy('Nombre_categoria')
            ->get()
            ->groupBy(fn (CategoriaIncidenciaActitudinal $c) => CategoriaIncidenciaResource::SEVERIDADES[$c->Nivel_severidad]
                .($c->Tipo_movimiento === 'SUMA' ? ' · suma' : ' · resta'))
            ->map(fn ($grupo) => $grupo->mapWithKeys(fn (CategoriaIncidenciaActitudinal $c) => [
                $c->ID_categoria => "{$c->Nombre_categoria} (".CategoriaIncidenciaResource::rango($c).')',
            ])->all())
            ->all();
    }

    protected function categoria(mixed $id): ?CategoriaIncidenciaActitudinal
    {
        return blank($id) ? null : CategoriaIncidenciaActitudinal::query()->find($id);
    }

    protected function esFija(mixed $id): bool
    {
        $categoria = $this->categoria($id);

        return $categoria !== null && $categoria->Puntos_min === $categoria->Puntos_max;
    }

    protected function hayConsulta(): bool
    {
        return filled($this->data['estudiante'] ?? null) && filled($this->data['fecha'] ?? null);
    }

    /** @return array{ID_gradoseccion: int, Seccion: string, ID_periodo: ?int, Bimestre: ?int, Punteo: float, Pendientes: int, Pendiente_neto: float}|null */
    protected function situacion(): ?array
    {
        if (! $this->hayConsulta()) {
            return null;
        }

        $clave = $this->data['estudiante'].'|'.$this->data['fecha'];

        if (($this->situacion['clave'] ?? null) !== $clave) {
            $this->situacion = [
                'clave' => $clave,
                'valor' => app(ActitudinalService::class)->situacion((int) $this->data['estudiante'], Carbon::parse($this->data['fecha'])->toDateString()),
            ];
        }

        return $this->situacion['valor'];
    }

    /** Punteo si se aprobara esta solicitud; null sin categoría, puntos o bimestre. */
    protected function quedaria(): ?float
    {
        $situacion = $this->situacion();
        $categoria = $this->categoria($this->data['categoria'] ?? null);
        $puntos = $this->data['puntos'] ?? null;

        if (! $situacion || $situacion['ID_periodo'] === null || ! $categoria || ! is_numeric($puntos)) {
            return null;
        }

        return round($situacion['Punteo'] + ActitudinalService::conSigno($categoria, $puntos), 2);
    }

    protected function fueraDeRango(?float $punteo): bool
    {
        return $punteo !== null && ($punteo < 0 || $punteo > 10);
    }
}
