<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Filament\Resources\EstudianteResource;
use App\Models\User;
use App\Models\Vistas\ResumenActitudinal;
use App\Models\Vistas\ResumenActitudinalAnual;
use App\Services\ActitudinalService;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Livewire\Attributes\Url;

/**
 * Control actitudinal > Punteos por sección: v_resumen_actitudinal por año,
 * bimestre y sección, o v_resumen_actitudinal_anual en la vista Anual. Un
 * clic en la fila abre la bitácora del estudiante. Inicializar bimestre
 * (Superadmin y Administrador) → sp_inicializar_actitudinal_periodo. El
 * docente guía solo ve sus secciones.
 */
class PunteosActitudinales extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Control actitudinal';

    protected static ?string $navigationLabel = 'Punteos por sección';

    protected static ?string $title = 'Punteos por sección';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'punteos-actitudinales';

    #[Url]
    public ?int $anio = null;

    /** 1 a 4, o "anual". */
    #[Url]
    public ?string $vista = null;

    #[Url]
    public ?int $seccion = null;

    public static function canAccess(): bool
    {
        return Alcance::veFichas(User::actual());
    }

    public function mount(): void
    {
        $servicio = app(ActitudinalService::class);
        $anios = $servicio->anios();

        if (! $this->anio || ! isset($anios[$this->anio])) {
            $this->anio = isset($anios[(int) now()->year]) ? (int) now()->year : (array_key_first($anios) ?? (int) now()->year);
        }

        if (! in_array($this->vista, ['1', '2', '3', '4', 'anual'], true)) {
            $this->vista = (string) $servicio->bimestreActual($this->anio);
        }

        if ($this->seccion && ! isset($this->opcionesSeccion()[$this->seccion])) {
            $this->seccion = null;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inicializar')
                ->label('Inicializar bimestre')
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->visible(fn () => Alcance::puede(User::actual(), Permiso::Cierre))
                ->modalDescription('Crea el punteo de 10 a cada estudiante que estuvo inscrito durante el bimestre y aún no lo tiene. No cambia los punteos que ya existen. El mantenimiento horario ya lo hace con los bimestres en curso.')
                ->modalSubmitActionLabel('Inicializar')
                ->fillForm(fn () => ['periodo' => $this->periodo()])
                ->schema([
                    Select::make('periodo')
                        ->label('Bimestre')
                        ->options(fn () => app(ActitudinalService::class)->bimestres($this->anio))
                        ->required(),
                ])
                ->action(function (array $data, Action $action) {
                    try {
                        $fila = app(ProcedimientosService::class)->inicializarActitudinalPeriodo((int) $data['periodo'])[0] ?? [];
                    } catch (ProcedimientoException $e) {
                        $e->notificar();
                        $action->halt();
                    }

                    Notification::make()
                        ->title(($fila['Filas_creadas'] ?? 0).' punteos creados')
                        ->success()
                        ->send();
                }),
        ];
    }

    public function filtros(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('anio')
                ->label('Año')
                ->options(fn () => app(ActitudinalService::class)->anios())
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(fn () => $this->refrescar()),
            Select::make('vista')
                ->label('Bimestre')
                ->options(['1' => 'Bimestre 1', '2' => 'Bimestre 2', '3' => 'Bimestre 3', '4' => 'Bimestre 4', 'anual' => 'Anual (promedio)'])
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(fn () => $this->refrescar()),
            Select::make('seccion')
                ->label('Sección')
                ->options(fn () => $this->opcionesSeccion())
                ->placeholder(fn () => $this->alcance() === null ? 'Todas' : 'Todas las mías')
                ->searchable()
                ->live()
                ->afterStateUpdated(fn () => $this->refrescar())
                ->columnSpan(2),
        ])->columns(4);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('filtros'),
            Callout::make(fn () => $this->sinPunteo().' estudiantes del bimestre aún no tienen punteo')
                ->description(fn () => Alcance::puede(User::actual(), Permiso::Cierre)
                    ? 'Estuvieron inscritos durante el bimestre pero no aparecen en la tabla. Use Inicializar bimestre para crearles su punteo de 10.'
                    : 'Estuvieron inscritos durante el bimestre pero no aparecen en la tabla. Un administrador puede inicializar el bimestre.')
                ->warning()
                ->visible(fn () => $this->vista !== 'anual' && $this->sinPunteo() > 0),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->consulta())
            ->defaultSort('Estudiante')
            ->recordAction('bitacora')
            ->emptyStateHeading('No hay punteos con estos filtros')
            ->emptyStateIcon('heroicon-o-chart-bar')
            ->columns([
                TextColumn::make('Codigo_personal')->label('Código')->searchable(),
                TextColumn::make('Estudiante')->searchable()->sortable()->wrap(),
                TextColumn::make('Texto_seccion')->label('Sección')->wrap()->toggleable(),
                TextColumn::make('Bimestres')->visible(fn () => $this->vista === 'anual'),
                TextColumn::make('Punteo')
                    ->label(fn () => $this->vista === 'anual' ? 'Promedio' : 'Punteo')
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 2))
                    ->weight('bold')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('Punteo', $direction)),
                TextColumn::make('Total_sumado')->label('Sumado')->formatStateUsing(fn ($state) => number_format((float) $state, 2))->color('success'),
                TextColumn::make('Total_restado')->label('Restado')->formatStateUsing(fn ($state) => number_format((float) $state, 2))->color('danger'),
                TextColumn::make('Incidencias_aplicadas')->label('Incidencias')->sortable(),
                TextColumn::make('Graves')->toggleable(),
                TextColumn::make('Moderadas')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('Menores')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('Reconocimientos')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                $this->accionBitacora(),
                Action::make('incidencia')
                    ->label('Registrar incidencia')
                    ->icon('heroicon-o-plus-circle')
                    ->iconButton()
                    ->color('gray')
                    ->visible(fn () => NuevaIncidencia::canAccess())
                    ->url(fn (Model $record) => NuevaIncidencia::getUrl(['estudiante' => $record->ID_estudiante])),
                Action::make('ficha')
                    ->label('Ficha')
                    ->icon('heroicon-o-identification')
                    ->iconButton()
                    ->color('gray')
                    ->url(fn (Model $record) => EstudianteResource::getUrl('view', ['record' => $record->ID_estudiante])),
            ]);
    }

    protected function accionBitacora(): Action
    {
        return Action::make('bitacora')
            ->label('Bitácora')
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->modalHeading(fn (Model $record) => "{$record->Estudiante} · ".($this->vista === 'anual' ? "año {$this->anio}" : "bimestre {$this->vista}"))
            ->modalDescription(fn (Model $record) => ($this->vista === 'anual' ? 'Promedio ' : 'Punteo ').number_format((float) $record->Punteo, 2))
            ->modalWidth(Width::SixExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->schema([
                RepeatableEntry::make('movimientos')
                    ->hiddenLabel()
                    ->state(fn (Model $record) => app(ActitudinalService::class)->bitacora(
                        (int) $record->ID_estudiante, $this->anio, $this->vista === 'anual' ? null : (int) $record->ID_periodo,
                    ))
                    ->placeholder('Sin movimientos: conserva sus 10 puntos.')
                    ->table([
                        TableColumn::make('Fecha'),
                        TableColumn::make('Bim.'),
                        TableColumn::make('Categoría'),
                        TableColumn::make('Puntos'),
                        TableColumn::make('Antes'),
                        TableColumn::make('Después'),
                        TableColumn::make('Comentario'),
                        TableColumn::make('Responsable'),
                    ])
                    ->schema([
                        TextEntry::make('Fecha_incidencia')->date('d/m/Y'),
                        TextEntry::make('Bimestre'),
                        TextEntry::make('Nombre_categoria'),
                        TextEntry::make('Movimiento')->color(fn (string $state) => str_starts_with($state, '+') ? 'success' : 'danger'),
                        TextEntry::make('Punteo_anterior'),
                        TextEntry::make('Punteo_nuevo'),
                        TextEntry::make('Comentario')->limit(80),
                        TextEntry::make('Usuario_responsable'),
                    ]),
            ]);
    }

    /** Bimestral (ResumenActitudinal) o anual (ResumenActitudinalAnual) con las mismas columnas. */
    protected function consulta(): Builder
    {
        $secciones = $this->seccion ? [$this->seccion] : $this->alcance();
        $seccionDelAnio = '(SELECT fn_texto_grado_seccion(h.ID_gradoseccion)
                              FROM Historial_estudiante h
                              JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                             WHERE h.ID_estudiante = %1$s.ID_estudiante AND gs.Anio = %1$s.Anio
                             ORDER BY h.Fecha_inicio DESC, h.ID_historial DESC LIMIT 1) AS Texto_seccion';

        if ($this->vista === 'anual') {
            return ResumenActitudinalAnual::query()
                ->where('v_resumen_actitudinal_anual.Anio', $this->anio)
                ->select('v_resumen_actitudinal_anual.*')
                ->selectRaw('Promedio_punteo AS Punteo')
                ->selectRaw(sprintf($seccionDelAnio, 'v_resumen_actitudinal_anual'))
                ->when($secciones !== null, fn (Builder $q) => $q->whereExists(fn (QueryBuilder $h) => $h
                    ->from('Historial_estudiante as hs')
                    ->whereColumn('hs.ID_estudiante', 'v_resumen_actitudinal_anual.ID_estudiante')
                    ->whereIn('hs.ID_gradoseccion', $secciones ?: [0])));
        }

        return ResumenActitudinal::query()
            ->where('v_resumen_actitudinal.ID_periodo', $this->periodo() ?? 0)
            ->select('v_resumen_actitudinal.*')
            ->selectRaw('Punteo_final AS Punteo')
            ->selectRaw(sprintf($seccionDelAnio, 'v_resumen_actitudinal'))
            ->when($secciones !== null, fn (Builder $q) => $q->whereExists(fn (QueryBuilder $h) => $h
                ->from('Historial_estudiante as hs')
                ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'hs.ID_gradoseccion')
                ->join('Periodo_jornada as pj', fn ($j) => $j->on('pj.ID_jornada', '=', 'gs.ID_jornada')->on('pj.ID_periodo', '=', 'v_resumen_actitudinal.ID_periodo'))
                ->whereColumn('hs.ID_estudiante', 'v_resumen_actitudinal.ID_estudiante')
                ->whereIn('hs.ID_gradoseccion', $secciones ?: [0])
                ->whereColumn('hs.Fecha_inicio', '<=', 'pj.Fecha_fin')
                ->whereRaw('COALESCE(hs.Fecha_fin, fn_fin_anio(gs.Anio)) >= pj.Fecha_inicio')));
    }

    protected function refrescar(): void
    {
        if ($this->seccion && ! isset($this->opcionesSeccion()[$this->seccion])) {
            $this->seccion = null;
        }

        $this->resetTable();
    }

    protected function periodo(): ?int
    {
        return $this->vista === 'anual' ? null : app(ActitudinalService::class)->periodo($this->anio, (int) $this->vista);
    }

    protected function sinPunteo(): int
    {
        $periodo = $this->periodo();

        return $periodo === null ? 0 : app(ActitudinalService::class)->sinPunteo($periodo, $this->seccion ? [$this->seccion] : $this->alcance());
    }

    /** @return array<int, string> Secciones del año; al docente, solo las suyas. */
    protected function opcionesSeccion(): array
    {
        $opciones = app(SeccionesService::class)->opciones($this->anio);
        $alcance = $this->alcance();

        return $alcance === null ? $opciones : array_intersect_key($opciones, array_flip($alcance));
    }

    /** @return list<int>|null null = todas las secciones. */
    protected function alcance(): ?array
    {
        $usuario = User::actual();

        return Alcance::veTodo($usuario) ? null : Alcance::seccionesDocente($usuario);
    }
}
