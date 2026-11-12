<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcedimientoException;
use App\Filament\Acciones\AccionesAsistencia;
use App\Models\GradoSeccion;
use App\Models\HistorialEstudiante;
use App\Services\AsistenciaService;
use App\Services\CalendarioService;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Support\Suspensiones;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * Asistencia > Pasar lista: inscritos vigentes de una sección en una fecha
 * (hoy por defecto) con su registro. Marcar llegada llama
 * sp_registrar_asistencia con método Manual y la base decide Presente o
 * Tarde; con registro, la acción es Corregir. Un día no lectivo se muestra
 * bloqueado con su motivo.
 */
class PasarLista extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';

    protected static ?string $navigationLabel = 'Pasar lista';

    protected static ?string $title = 'Pasar lista';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'pasar-lista';

    #[Url]
    public ?int $seccion = null;

    #[Url]
    public ?string $fecha = null;

    /** @var array{clave: string, texto: string, motivo: ?string}|null */
    protected ?array $estadoDia = null;

    public static function canAccess(): bool
    {
        return AccionesAsistencia::puedeRegistrar();
    }

    public function mount(): void
    {
        $hoy = now()->toDateString();

        if (blank($this->fecha) || $this->fecha > $hoy || ! strtotime($this->fecha)) {
            $this->fecha = $hoy;
        }
    }

    public function filtros(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('seccion')
                ->label('Sección')
                ->options(fn () => app(SeccionesService::class)->opciones(Carbon::parse($this->fecha)->year))
                ->searchable()
                ->placeholder('Elija una sección')
                ->live()
                ->afterStateUpdated(fn () => $this->refrescar())
                ->columnSpan(2),
            DatePicker::make('fecha')
                ->label('Fecha')
                ->maxDate(now()->toDateString())
                ->required()
                ->live()
                ->afterStateUpdated(fn () => $this->refrescar()),
        ])->columns(4);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('filtros'),
            Callout::make(fn () => 'No es día lectivo para '.$this->seccionActual()?->jornada?->Nombre_jornada)
                ->description(fn () => ucfirst((string) $this->estadoDia()['motivo']).'. No se puede registrar asistencia.')
                ->warning()
                ->visible(fn () => $this->estadoDia()['clave'] === 'no_lectivo'),
            Callout::make(fn () => $this->textoVentana())
                ->description(fn () => match ($this->estadoDia()['clave']) {
                    'cerrado' => 'El día ya está cerrado: los que no llegaron tienen Ausente y los suspendidos, Suspendido. Para cambiar un registro use Corregir.',
                    'terminada' => 'La jornada ya terminó; el cierre automático generará las ausencias. Para cambiar un registro use Corregir.',
                    default => 'La base decide Presente o Tarde según la hora de llegada.',
                })
                ->info()
                ->visible(fn () => filled($this->seccion) && $this->estadoDia()['clave'] !== 'no_lectivo'),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => HistorialEstudiante::query()
                ->join('Estudiante as e', 'e.ID_estudiante', '=', 'Historial_estudiante.ID_estudiante')
                ->leftJoin('Asistencia as a', fn ($j) => $j
                    ->on('a.ID_estudiante', '=', 'Historial_estudiante.ID_estudiante')
                    ->where('a.Fecha', '=', $this->fecha))
                ->leftJoin('Estado_asistencia as ea', 'ea.ID_estado', '=', 'a.ID_estado')
                ->leftJoin('Suspension_estudiante as su', fn ($j) => $j
                    ->on('su.ID_estudiante', '=', 'Historial_estudiante.ID_estudiante')
                    ->where('su.Estado', '=', 1)
                    ->where('su.Fecha_inicio', '<=', $this->fecha)
                    ->where('su.Fecha_fin', '>=', $this->fecha))
                ->where('Historial_estudiante.ID_gradoseccion', $this->seccion ?? 0)
                ->where('Historial_estudiante.Fecha_inicio', '<=', $this->fecha)
                ->where(fn (Builder $q) => $q->whereNull('Historial_estudiante.Fecha_fin')->orWhere('Historial_estudiante.Fecha_fin', '>=', $this->fecha))
                ->select('Historial_estudiante.ID_historial', 'Historial_estudiante.ID_estudiante',
                    'e.Codigo_personal', 'e.Nombre', 'e.Apellido', 'e.Estado as Estado_estudiante',
                    'a.ID_asistencia', 'a.Hora', 'a.Observacion', 'a.Metodo_registro', 'a.Fecha_correccion', 'ea.Nombre_estado',
                    'su.ID_suspension', 'su.Fecha_fin as Suspension_fin'))
            ->defaultSort(fn (Builder $query) => $query->orderBy('e.Apellido')->orderBy('e.Nombre'))
            ->paginated(false)
            ->emptyStateHeading(fn () => blank($this->seccion) ? 'Elija una sección' : 'No hay inscritos en esa fecha')
            ->emptyStateIcon('heroicon-o-user-group')
            ->columns([
                TextColumn::make('Codigo_personal')->label('Código'),
                TextColumn::make('Apellido')
                    ->label('Estudiante')
                    ->formatStateUsing(fn (HistorialEstudiante $record) => "{$record->Apellido}, {$record->Nombre}")
                    ->description(fn (HistorialEstudiante $record) => match (true) {
                        (int) $record->Estado_estudiante !== 1 => 'Inactivo',
                        filled($record->ID_suspension) => 'Suspendido hasta el '.Carbon::parse($record->Suspension_fin)->format('d/m/Y'),
                        default => null,
                    }),
                TextColumn::make('Nombre_estado')
                    ->label('Registro')
                    ->badge()
                    ->state(fn (HistorialEstudiante $record) => $record->Nombre_estado ?? (filled($record->ID_suspension) ? 'Suspendido' : 'Sin registro'))
                    ->color(fn (string $state) => Suspensiones::colorEstado($state)),
                TextColumn::make('Hora')->time('H:i')->placeholder('—'),
                TextColumn::make('Metodo_registro')->label('Método')->placeholder('—'),
                TextColumn::make('Fecha_correccion')->label('Corregida')->dateTime('d/m H:i')->placeholder('—'),
            ])
            ->recordActions([
                $this->accionMarcar(),
                AccionesAsistencia::corregir(),
            ])
            ->toolbarActions([
                BulkAction::make('marcarVarios')
                    ->label('Marcar llegada')
                    ->icon('heroicon-o-check-circle')
                    ->visible(fn () => $this->puedeMarcar())
                    ->modalHeading('Marcar llegada de los seleccionados')
                    ->modalDescription('Solo a los que aún no tienen registro. Todos con la misma hora.')
                    ->fillForm(fn () => ['hora' => $this->horaSugerida()])
                    ->schema([
                        TimePicker::make('hora')->label('Hora de llegada')->seconds(false)->required(),
                    ])
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (array $data, Collection $records) => $this->marcarVarios($records, $data['hora'])),
            ])
            ->checkIfRecordIsSelectableUsing(fn (HistorialEstudiante $record) => blank($record->ID_asistencia) && blank($record->ID_suspension) && (int) $record->Estado_estudiante === 1);
    }

    protected function accionMarcar(): Action
    {
        return Action::make('marcar')
            ->label('Marcar llegada')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (HistorialEstudiante $record) => blank($record->ID_asistencia)
                && blank($record->ID_suspension)
                && (int) $record->Estado_estudiante === 1
                && $this->puedeMarcar())
            ->modalHeading(fn (HistorialEstudiante $record) => "Llegada de {$record->Nombre} {$record->Apellido}")
            ->modalDescription(fn () => $this->textoVentana())
            ->modalSubmitActionLabel('Registrar')
            ->fillForm(fn () => ['hora' => $this->horaSugerida()])
            ->schema([
                TimePicker::make('hora')->label('Hora de llegada')->seconds(false)->required(),
                TextInput::make('observacion')->label('Observación')->maxLength(255),
            ])
            ->action(function (array $data, HistorialEstudiante $record, Action $action) {
                $fila = AccionesAsistencia::llamar($action, fn (ProcedimientosService $sp) => $sp->registrarAsistencia(
                    (int) $record->ID_estudiante, $this->momento($data['hora']), 'Manual', $data['observacion'] ?: null,
                ));

                Notification::make()
                    ->title("{$record->Nombre} {$record->Apellido}: ".($fila['Estado'] ?? 'registrado'))
                    ->success()
                    ->send();
            });
    }

    /** @param  Collection<int, HistorialEstudiante>  $registros */
    protected function marcarVarios(Collection $registros, string $hora): void
    {
        $sp = app(ProcedimientosService::class);
        $estados = [];
        $errores = [];

        foreach ($registros as $registro) {
            try {
                $fila = $sp->registrarAsistencia((int) $registro->ID_estudiante, $this->momento($hora), 'Manual')[0] ?? [];
                $estados[] = $fila['Estado'] ?? '';
            } catch (ProcedimientoException $e) {
                $errores[] = "{$registro->Apellido}, {$registro->Nombre}: {$e->getMessage()}";
            }
        }

        $resumen = collect($estados)->countBy()->map(fn ($n, $estado) => "{$n} {$estado}")->implode(', ');

        Notification::make()
            ->title(count($estados).' llegadas registradas'.($resumen ? " ({$resumen})" : ''))
            ->body($errores === [] ? null : implode("\n", array_slice($errores, 0, 5)))
            ->status($errores === [] ? 'success' : 'warning')
            ->persistent($errores !== [])
            ->send();
    }

    protected function puedeMarcar(): bool
    {
        return filled($this->seccion) && in_array($this->estadoDia()['clave'], ['sin_empezar', 'en_registro', 'terminada'], true);
    }

    protected function refrescar(): void
    {
        $this->estadoDia = null;

        if (filled($this->seccion) && ! array_key_exists($this->seccion, app(SeccionesService::class)->opciones(Carbon::parse($this->fecha)->year))) {
            $this->seccion = null;
        }

        $this->resetTable();
    }

    protected function seccionActual(): ?GradoSeccion
    {
        return blank($this->seccion) ? null : GradoSeccion::query()->with('jornada')->find($this->seccion);
    }

    /** @return array{clave: string, texto: string, motivo: ?string} */
    protected function estadoDia(): array
    {
        $jornada = $this->seccionActual()?->jornada;

        if (! $jornada) {
            return ['clave' => 'sin_seccion', 'texto' => '', 'motivo' => null];
        }

        return $this->estadoDia ??= app(AsistenciaService::class)->estadoDia($jornada, $this->fecha);
    }

    protected function textoVentana(): string
    {
        $jornada = $this->seccionActual()?->jornada;

        if (! $jornada) {
            return '';
        }

        $v = app(CalendarioService::class)->ventana($jornada->Hora_inicio, $jornada->Hora_fin, $jornada->Tolerancia_min, $jornada->Anticipacion_min);

        return "{$jornada->Nombre_jornada}: abre a las {$v['abre']}, Presente hasta las {$v['presente_hasta']}, Tarde hasta las {$v['cierre']}.";
    }

    /** Hoy: la hora actual. Un día pasado: la hora de inicio de la jornada. */
    protected function horaSugerida(): string
    {
        if ($this->fecha === now()->toDateString()) {
            return now()->format('H:i');
        }

        return substr((string) $this->seccionActual()?->jornada?->Hora_inicio, 0, 5);
    }

    protected function momento(string $hora): string
    {
        return "{$this->fecha} ".substr($hora, 0, 5).':00';
    }
}
