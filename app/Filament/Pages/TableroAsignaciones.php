<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Models\CicloEscolar;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Services\AsignacionesService;
use App\Services\CalendarioService;
use App\Services\ProcedimientosService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * Asignación docente > Tablero de asignaciones: una fila por sección del
 * año con su docente activo hoy y el programado. Asignar, cambiar, quitar
 * y cancelar programada van por sus sp_*; las reglas de fechas, traslapes y
 * docentes inactivos las valida la base y sus mensajes se muestran tal cual.
 */
class TableroAsignaciones extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Personas';

    protected static ?string $navigationLabel = 'Asignación docente';

    protected static ?string $title = 'Tablero de asignaciones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'asignaciones';

    #[Url]
    public ?int $anio = null;

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Asignacion);
    }

    public function mount(): void
    {
        $anios = CicloEscolar::query()->pluck('Anio')->map(fn ($a) => (int) $a);

        if (! $anios->contains($this->anio)) {
            $this->anio = $anios->contains((int) now()->year) ? (int) now()->year : $anios->max();
        }
    }

    public function filtros(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('anio')
                ->label('Año')
                ->options(fn () => CicloEscolar::query()->orderByDesc('Anio')->pluck('Anio', 'Anio')->all())
                ->placeholder('Primero cree un año académico')
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(fn () => $this->resetTable()),
        ])->columns(4);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('filtros'),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => AsignacionesService::conDocentes(
                GradoSeccion::query()->with('jornada')->where('Grado_seccion.Anio', $this->anio ?? 0),
            ))
            ->defaultSort(fn (Builder $query) => $query
                ->orderBy('Grado_seccion.ID_nivel')
                ->orderBy('Grado_seccion.Grado')
                ->orderBy('Grado_seccion.Seccion')
                ->orderBy('Grado_seccion.ID_jornada'))
            ->description(fn () => $this->resumen())
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('No hay secciones en este año')
            ->emptyStateDescription('Créelas en Estructura académica > Secciones.')
            ->columns([
                TextColumn::make('Texto')->label('Sección')->wrap(),
                TextColumn::make('jornada.Nombre_jornada')->label('Jornada'),
                TextColumn::make('Docente_vigente')
                    ->label('Docente hoy')
                    ->state(fn (GradoSeccion $record) => $record->Docente_vigente ?? 'Sin docente')
                    ->color(fn (GradoSeccion $record) => $record->Docente_vigente ? null : 'danger')
                    ->weight(fn (GradoSeccion $record) => $record->Docente_vigente ? null : FontWeight::SemiBold)
                    ->icon(fn (GradoSeccion $record) => $record->Docente_vigente ? null : 'heroicon-m-exclamation-triangle')
                    ->description(fn (GradoSeccion $record) => $record->Vigente_hasta
                        ? 'hasta el '.Carbon::parse($record->Vigente_hasta)->format('d/m/Y')
                        : null),
                TextColumn::make('Docente_programado')
                    ->label('Programado')
                    ->placeholder('—')
                    ->description(fn (GradoSeccion $record) => $record->Programado_desde
                        ? 'desde el '.Carbon::parse($record->Programado_desde)->format('d/m/Y')
                        : null),
                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (GradoSeccion $record) => match (true) {
                        filled($record->Docente_vigente) => 'Con docente',
                        filled($record->Docente_programado) => 'Solo programado',
                        default => 'Sin docente',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'Con docente' => 'success',
                        'Solo programado' => 'info',
                        default => 'danger',
                    }),
            ])
            ->filters([
                SelectFilter::make('cobertura')
                    ->label('Estado')
                    ->options([
                        'sin' => 'Sin docente hoy',
                        'con' => 'Con docente hoy',
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'sin' => $query->whereNotIn('Grado_seccion.ID_gradoseccion', self::conDocenteHoy()),
                        'con' => $query->whereIn('Grado_seccion.ID_gradoseccion', self::conDocenteHoy()),
                        default => $query,
                    }),
                SelectFilter::make('ID_jornada')
                    ->label('Jornada')
                    ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all()),
                SelectFilter::make('ID_nivel')
                    ->label('Nivel')
                    ->options(fn () => NivelAcademico::query()->orderBy('ID_nivel')->pluck('Nombre_nivel', 'ID_nivel')->all()),
            ])
            ->recordActions([
                $this->accionLineaDeTiempo(),
                ActionGroup::make([
                    $this->accionAsignar(),
                    $this->accionCambiar(),
                    $this->accionQuitar(),
                    $this->accionCancelar(),
                ]),
            ]);
    }

    protected function accionLineaDeTiempo(): Action
    {
        return Action::make('linea')
            ->label('Línea de tiempo')
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->modalHeading(fn (GradoSeccion $record) => $record->Texto)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->schema([
                RepeatableEntry::make('linea')
                    ->hiddenLabel()
                    ->state(fn (GradoSeccion $record) => app(AsignacionesService::class)->lineaDeTiempo($record->ID_gradoseccion))
                    ->placeholder('Esta sección nunca ha tenido docente.')
                    ->table([
                        TableColumn::make('Docente'),
                        TableColumn::make('Desde'),
                        TableColumn::make('Hasta'),
                        TableColumn::make('Estado'),
                        TableColumn::make('Motivo'),
                    ])
                    ->schema([
                        TextEntry::make('Docente'),
                        TextEntry::make('Fecha_inicio')->date('d/m/Y'),
                        TextEntry::make('Fecha_fin_efectiva')->date('d/m/Y'),
                        TextEntry::make('Estado_actual')->badge()->color(fn (string $state) => AsignacionesService::color($state)),
                        TextEntry::make('Motivo_cambio')->placeholder('—'),
                    ]),
            ]);
    }

    /** Disponible mientras la sección no tenga un docente activo sin fecha de fin. */
    protected function accionAsignar(): Action
    {
        return Action::make('asignar')
            ->label('Asignar docente')
            ->icon('heroicon-o-user-plus')
            ->color('success')
            ->visible(fn (GradoSeccion $record) => blank($record->Docente_vigente) || filled($record->Vigente_hasta))
            ->modalHeading(fn (GradoSeccion $record) => "Asignar docente · {$record->Texto}")
            ->modalDescription('Sin fecha de fin, la asignación dura hasta el 31 de diciembre. No puede traslaparse con otra de la sección.')
            ->modalSubmitActionLabel('Asignar')
            ->fillForm(fn (GradoSeccion $record) => ['inicio' => $this->fechaSugerida($record)])
            ->schema(fn (GradoSeccion $record) => [
                Select::make('docente')
                    ->label('Docente')
                    ->options(fn () => app(AsignacionesService::class)->docentesActivos())
                    ->searchable()
                    ->required(),
                DatePicker::make('inicio')
                    ->label('Desde')
                    ->minDate("{$record->Anio}-01-01")
                    ->maxDate("{$record->Anio}-12-31")
                    ->required(),
                DatePicker::make('fin')
                    ->label('Hasta')
                    ->helperText('Opcional.')
                    ->afterOrEqual('inicio')
                    ->maxDate("{$record->Anio}-12-31")
                    ->live(),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->helperText('Obligatorio si indica fecha de fin.')
                    ->required(fn (Get $get) => filled($get('fin')))
                    ->maxLength(255),
            ])
            ->action(function (array $data, GradoSeccion $record, Action $action) {
                $this->llamar($action, fn (ProcedimientosService $sp) => $sp->asignarDocente(
                    $record->ID_gradoseccion, (int) $data['docente'], $data['inicio'], $data['fin'] ?: null, $data['motivo'] ?: null,
                ));

                Notification::make()
                    ->title(Carbon::parse($data['inicio'])->isFuture() ? 'Asignación programada' : 'Docente asignado')
                    ->body($record->Texto)
                    ->success()
                    ->send();
            });
    }

    protected function accionCambiar(): Action
    {
        return Action::make('cambiar')
            ->label('Cambiar docente')
            ->icon('heroicon-o-arrows-right-left')
            ->color('info')
            ->visible(fn (GradoSeccion $record) => filled($record->Docente_vigente))
            ->modalHeading(fn (GradoSeccion $record) => "Cambiar docente · {$record->Texto}")
            ->modalDescription(fn (GradoSeccion $record) => "Docente actual: {$record->Docente_vigente}. Termina el día anterior al cambio; "
                .'si la fecha es futura, el nuevo queda programado. Las programaciones posteriores se cancelan.')
            ->modalSubmitActionLabel('Cambiar')
            ->fillForm(fn (GradoSeccion $record) => ['fecha' => $this->fechaSugerida($record)])
            ->schema(fn (GradoSeccion $record) => [
                Select::make('docente')
                    ->label('Nuevo docente')
                    ->options(fn () => app(AsignacionesService::class)->docentesActivos((int) $record->ID_docente_vigente))
                    ->searchable()
                    ->required(),
                DatePicker::make('fecha')
                    ->label('Desde')
                    ->helperText('Primer día del nuevo docente.')
                    ->minDate("{$record->Anio}-01-01")
                    ->maxDate("{$record->Anio}-12-31")
                    ->required(),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, GradoSeccion $record, Action $action) {
                $this->llamar($action, fn (ProcedimientosService $sp) => $sp->cambiarDocente(
                    $record->ID_gradoseccion, (int) $data['docente'], $data['fecha'], $data['motivo'],
                ));

                Notification::make()
                    ->title(Carbon::parse($data['fecha'])->isFuture() ? 'Cambio programado' : 'Docente cambiado')
                    ->body($record->Texto)
                    ->success()
                    ->send();
            });
    }

    protected function accionQuitar(): Action
    {
        return Action::make('quitar')
            ->label('Quitar docente')
            ->icon('heroicon-o-user-minus')
            ->color('danger')
            ->visible(fn (GradoSeccion $record) => filled($record->Docente_vigente))
            ->modalHeading(fn (GradoSeccion $record) => "Quitar a {$record->Docente_vigente}")
            ->modalDescription('La sección queda sin docente a partir del día siguiente. Las asignaciones programadas para después no cambian.')
            ->modalSubmitActionLabel('Quitar')
            ->fillForm(['fecha' => now()->toDateString()])
            ->schema(fn (GradoSeccion $record) => [
                DatePicker::make('fecha')
                    ->label('Último día')
                    ->minDate("{$record->Anio}-01-01")
                    ->maxDate("{$record->Anio}-12-31")
                    ->required(),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, GradoSeccion $record, Action $action) {
                $this->llamar($action, fn (ProcedimientosService $sp) => $sp->quitarDocente(
                    $record->ID_gradoseccion, $data['fecha'], $data['motivo'],
                ));

                Notification::make()
                    ->title('Docente quitado')
                    ->body("{$record->Texto}: último día ".Carbon::parse($data['fecha'])->format('d/m/Y').'.')
                    ->success()
                    ->send();
            });
    }

    protected function accionCancelar(): Action
    {
        return Action::make('cancelar')
            ->label('Cancelar programada')
            ->icon('heroicon-o-x-circle')
            ->color('warning')
            ->visible(fn (GradoSeccion $record) => filled($record->ID_asignacion_programada))
            ->modalHeading('Cancelar asignación programada')
            ->modalDescription(fn (GradoSeccion $record) => "{$record->Docente_programado} desde el "
                .Carbon::parse($record->Programado_desde)->format('d/m/Y').'. Queda en la línea de tiempo como cancelada.')
            ->modalSubmitActionLabel('Cancelar asignación')
            ->schema([
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, GradoSeccion $record, Action $action) {
                $this->llamar($action, fn (ProcedimientosService $sp) => $sp->cancelarAsignacionDocente(
                    (int) $record->ID_asignacion_programada, $data['motivo'],
                ));

                Notification::make()->title('Asignación cancelada')->body($record->Texto)->success()->send();
            });
    }

    /** @param  callable(ProcedimientosService): array  $llamada */
    protected function llamar(Action $action, callable $llamada): void
    {
        try {
            $llamada(app(ProcedimientosService::class));
        } catch (ProcedimientoException $e) {
            $e->notificar();
            $action->halt();
        }
    }

    /**
     * Hoy si la sección es de este año; si no, el inicio del primer
     * bimestre de su jornada (o el 1 de enero si aún no tiene fechas).
     */
    protected function fechaSugerida(GradoSeccion $seccion): string
    {
        $anio = (int) $seccion->Anio;
        $inicio = app(CalendarioService::class)->fechasBimestres($anio)[$seccion->ID_jornada][1][0] ?? "{$anio}-01-01";

        return $anio === (int) now()->year ? max($inicio, now()->toDateString()) : $inicio;
    }

    protected function resumen(): ?string
    {
        if (blank($this->anio)) {
            return null;
        }

        $total = GradoSeccion::query()->where('Anio', $this->anio)->count();
        $con = GradoSeccion::query()->where('Anio', $this->anio)->whereIn('ID_gradoseccion', self::conDocenteHoy())->count();
        $sin = $total - $con;

        return "{$total} secciones · {$con} con docente hoy · {$sin} sin docente";
    }

    protected static function conDocenteHoy(): \Illuminate\Database\Query\Builder
    {
        return DB::table('v_asignacion_docente')->select('ID_gradoseccion')->where('ID_estado_actual', 1);
    }
}
