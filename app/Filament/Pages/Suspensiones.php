<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Filament\Resources\EstudianteResource;
use App\Models\User;
use App\Models\Vistas\SuspensionEstudiante;
use App\Services\PlantillasService;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Services\SuspensionesService as Servicio;
use App\Support\Alcance;
use App\Support\Suspensiones as Apoyo;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * Control actitudinal > Suspensiones y permisos: registrar una suspensión
 * disciplinaria o un permiso justificado (sp_registrar_suspension con su
 * tipo), ver los que están en curso y programados, el historial de un año
 * y bimestre (el actual por defecto) y las gráficas del año.
 *
 * - Disciplinaria: empieza hoy o después; sus días lectivos se cierran como
 *   Suspendido. Desde la Bandeja de solicitudes se llega con ?solicitud= y
 *   el registro abierto con el estudiante de la incidencia; al registrar se
 *   ofrece ir a Plantillas de incidencias con todo cargado.
 * - Justificada (permiso por motivo Médico, Familiar u Otro): puede ser de
 *   fechas pasadas, de hoy o futuras; sus días lectivos quedan Justificado
 *   y las ausencias ya registradas en el rango pasan a Justificado.
 *
 * Las dos quedan dentro de un solo bimestre de la jornada del estudiante,
 * llevan un comentario obligatorio y sus días no cuentan en las métricas.
 * "Levantar" adelanta el regreso o anula la que no ha empezado
 * (sp_levantar_suspension).
 */
class Suspensiones extends Page implements HasTable
{
    use HasTabs;
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Control actitudinal';

    protected static ?string $navigationLabel = 'Suspensiones y permisos';

    protected static ?string $title = 'Suspensiones y permisos';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-no-symbol';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'suspensiones';

    #[Url(as: 'vista')]
    public ?string $activeTab = null;

    /** Incidencia aprobada desde la que se llega (Bandeja de solicitudes). */
    #[Url]
    public ?int $solicitud = null;

    #[Url]
    public ?int $anio = null;

    #[Url]
    public ?int $bimestre = null;

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Incidencia);
    }

    public function mount(): void
    {
        if (! in_array($this->activeTab, ['vigentes', 'historial', 'graficas'], true)) {
            $this->activeTab = null;
        }
        $this->loadDefaultActiveTab();

        $actual = app(Servicio::class)->bimestreActual();
        $this->anio ??= $actual['anio'];
        $this->bimestre = in_array($this->bimestre, [1, 2, 3, 4], true) ? $this->bimestre : $actual['unidad'];

        // Desde la Bandeja: el registro se abre al cargar la página, con el estudiante de la incidencia.
        if ($this->solicitud) {
            if (app(Servicio::class)->solicitud($this->solicitud)) {
                $this->defaultAction = 'registrar';
                $this->defaultActionArguments = ['solicitud' => $this->solicitud];
            } else {
                $this->solicitud = null;
            }
        }
    }

    public function getSubheading(): ?string
    {
        return 'La suspensión disciplinaria empieza hoy o después; el permiso justificado puede ser también de días pasados. '
            .'Las dos quedan dentro de un bimestre y sus días no cuentan como ausencias.';
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $hoy = now()->toDateString();

        return [
            'vigentes' => Tab::make('En curso y programados')
                ->icon('heroicon-o-no-symbol')
                ->badge(fn () => SuspensionEstudiante::query()->where('Estado', 1)
                    ->where('Fecha_inicio', '<=', $hoy)->where('Fecha_fin', '>=', $hoy)->count() ?: null)
                ->badgeColor('danger')
                ->badgeTooltip('Suspendidos o con permiso hoy')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('Estado', 1)->where('Fecha_fin', '>=', $hoy)),
            'historial' => Tab::make('Historial')
                ->icon('heroicon-o-clock')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('Anio', $this->anio)->where('Bimestre', $this->bimestre)),
            'graficas' => Tab::make('Gráficas')
                ->icon('heroicon-o-chart-bar')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereRaw('1 = 0')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->accionRegistrar(Servicio::JUSTIFICADA),
            $this->accionRegistrar(Servicio::DISCIPLINARIA),
        ];
    }

    public function filtros(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('anio')
                ->label('Año')
                ->options(fn () => app(Servicio::class)->anios() ?: [(int) now()->year => (int) now()->year])
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(fn () => $this->refrescar()),
            Select::make('bimestre')
                ->label('Bimestre')
                ->options([1 => 'Bimestre 1', 2 => 'Bimestre 2', 3 => 'Bimestre 3', 4 => 'Bimestre 4'])
                ->selectablePlaceholder(false)
                ->live()
                ->visible(fn () => $this->activeTab === 'historial')
                ->afterStateUpdated(fn () => $this->refrescar()),
        ])->columns(4);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getTabsContentComponent(),
            EmbeddedSchema::make('filtros')->visible(fn () => in_array($this->activeTab, ['historial', 'graficas'], true)),
            Callout::make('Suspensiones y permisos de un año y bimestre')
                ->description('Todos los registrados en el bimestre elegido: en curso, programados, terminados y anulados.')
                ->info()
                ->visible(fn () => $this->activeTab === 'historial'),
            Grid::make(['default' => 1, 'lg' => 2])
                ->components(fn () => $this->activeTab === 'graficas' ? $this->graficas() : [])
                ->visible(fn () => $this->activeTab === 'graficas'),
            EmbeddedTable::make()->visible(fn () => $this->activeTab !== 'graficas'),
        ]);
    }

    /** @return list<View> las gráficas del año elegido (sin las anuladas) */
    protected function graficas(): array
    {
        $g = app(Servicio::class)->graficas((int) $this->anio);
        $r = $g['resumen'];
        $vista = fn (string $titulo, ?string $descripcion, string $tipo, array $datos, array $opciones = []) => View::make('filament.graficas.grafica')
            ->viewData(compact('titulo', 'descripcion', 'tipo', 'datos', 'opciones') + ['vacio' => "Sin suspensiones ni permisos en {$this->anio}"]);
        $apiladas = ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true, 'ticks' => ['precision' => 0]]]];
        $horizontal = ['indexAxis' => 'y', 'scales' => ['x' => ['stacked' => true, 'ticks' => ['precision' => 0]], 'y' => ['stacked' => true]]];

        return [
            $vista('Registradas por mes',
                "{$r['disciplinarias']} suspensiones disciplinarias y {$r['justificadas']} permisos justificados en {$this->anio}, por el mes en que empiezan.",
                'bar', $g['mes'], $apiladas),
            $vista('Días lectivos por motivo',
                "{$r['dias_suspendido']} días suspendido y {$r['dias_justificado']} días justificado, de {$r['estudiantes']} estudiantes. Ninguno cuenta como ausencia.",
                'doughnut', $g['motivos']),
            $vista('Secciones con más días', 'Las 10 secciones con más días lectivos de suspensión o permiso.', 'bar', $g['secciones'], $horizontal),
            $vista('Estudiantes con más días', 'Los 10 estudiantes con más días lectivos de suspensión o permiso.', 'bar', $g['estudiantes'], $horizontal),
        ];
    }

    protected function refrescar(): void
    {
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->modifyQueryWithActiveTab(SuspensionEstudiante::query()))
            ->defaultSort(fn (Builder $query) => $this->activeTab === 'historial'
                ? $query->orderByDesc('Fecha_inicio')->orderByDesc('ID_suspension')
                : $query->orderBy('Fecha_inicio')->orderBy('Apellido'))
            ->emptyStateHeading(fn () => $this->activeTab === 'historial'
                ? "No hubo suspensiones ni permisos en el bimestre {$this->bimestre} de {$this->anio}"
                : 'No hay estudiantes suspendidos ni con permiso, ni registros programados')
            ->emptyStateIcon('heroicon-o-face-smile')
            ->columns([
                TextColumn::make('Apellido')
                    ->label('Estudiante')
                    ->formatStateUsing(fn (SuspensionEstudiante $record) => "{$record->Apellido}, {$record->Nombre}")
                    ->description(fn (SuspensionEstudiante $record) => "{$record->Codigo_personal} · ".preg_replace('/\s*\(\d{4}\)\s*$/', '', (string) $record->Grado_seccion_texto))
                    ->searchable(['Codigo_personal', 'Nombre', 'Apellido'])
                    ->url(fn (SuspensionEstudiante $record) => EstudianteResource::getUrl('view', ['record' => $record->ID_estudiante]))
                    ->wrap(),
                TextColumn::make('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === Servicio::JUSTIFICADA ? 'Permiso justificado' : 'Disciplinaria')
                    ->description(fn (SuspensionEstudiante $record) => $record->Motivo)
                    ->color(fn (string $state) => $state === Servicio::JUSTIFICADA ? 'info' : 'danger'),
                TextColumn::make('Fecha_inicio')
                    ->label('Desde')
                    ->date('D d/m/Y')
                    ->sortable(),
                TextColumn::make('Fecha_fin')
                    ->label('Hasta')
                    ->date('D d/m/Y')
                    ->description(fn (SuspensionEstudiante $record) => $record->Levantada
                        ? 'Levantada (era hasta el '.$record->Fecha_fin_original->format('d/m').')'
                        : null)
                    ->sortable(),
                TextColumn::make('Dias_lectivos')
                    ->label('Días')
                    ->tooltip('Días lectivos de su jornada que quedan como Suspendido o Justificado.')
                    ->alignCenter(),
                TextColumn::make('Bimestre')
                    ->formatStateUsing(fn (SuspensionEstudiante $record) => "{$record->Bimestre} · {$record->Anio}")
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('Estado_actual')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (string $state) => Apoyo::colorSuspension($state)),
                TextColumn::make('Comentario')
                    ->limit(90)
                    ->tooltip(fn (SuspensionEstudiante $record) => mb_strlen((string) $record->Comentario) > 90 ? $record->Comentario : null)
                    ->wrap(),
                TextColumn::make('Categoria_incidencia')
                    ->label('Incidencia')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('Usuario_registro')
                    ->label('Registró')
                    ->description(fn (SuspensionEstudiante $record) => $record->Fecha_registro?->format('d/m/Y H:i'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('Motivo_levantamiento')
                    ->label('Levantamiento')
                    ->description(fn (SuspensionEstudiante $record) => $record->Usuario_levantamiento)
                    ->placeholder('—')
                    ->limit(60)
                    ->wrap()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('tipo')
                    ->label('Tipo')
                    ->options([Servicio::DISCIPLINARIA => 'Disciplinaria', Servicio::JUSTIFICADA => 'Permiso justificado'])
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('Tipo', $v))),
                SelectFilter::make('motivo')
                    ->label('Motivo del permiso')
                    ->options(array_combine(Servicio::MOTIVOS, Servicio::MOTIVOS))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('Motivo', $v))),
                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options(array_combine(Apoyo::ESTADOS, Apoyo::ESTADOS))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('Estado_actual', $v))),
                SelectFilter::make('seccion')
                    ->label('Sección')
                    ->options(fn () => app(SeccionesService::class)->opciones((int) now()->year - 1) + app(SeccionesService::class)->opciones())
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('ID_gradoseccion', $v))),
            ])
            ->recordActions([
                $this->accionLevantar(),
                Action::make('documento')
                    ->label('Documento')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->visible(fn (SuspensionEstudiante $record) => $record->Estado === 1 && $record->Tipo === Servicio::DISCIPLINARIA && PlantillasIncidencia::canAccess())
                    ->url(fn (SuspensionEstudiante $record) => self::urlPlantillas((int) $record->ID_suspension, $record->ID_solicitud ? (int) $record->ID_solicitud : null)),
            ]);
    }

    /** Plantillas de incidencias con la suspensión (y su incidencia, si tiene) cargadas. */
    public static function urlPlantillas(int $idSuspension, ?int $idSolicitud): string
    {
        return PlantillasIncidencia::getUrl(array_filter(['solicitud' => $idSolicitud, 'suspension' => $idSuspension]));
    }

    /**
     * Registrar: "registrar" (suspensión disciplinaria, también desde la
     * Bandeja) o "registrarPermiso" (permiso justificado). Mismo formulario;
     * cambian las fechas permitidas, el motivo y lo que pasa con los días.
     */
    protected function accionRegistrar(string $tipo): Action
    {
        $justificada = $tipo === Servicio::JUSTIFICADA;

        return Action::make($justificada ? 'registrarPermiso' : 'registrar')
            ->label($justificada ? 'Registrar permiso justificado' : 'Registrar suspensión')
            ->icon($justificada ? 'heroicon-o-document-check' : 'heroicon-o-no-symbol')
            ->color($justificada ? 'info' : 'danger')
            ->modalHeading($justificada ? 'Registrar permiso justificado' : 'Registrar suspensión disciplinaria')
            ->modalDescription($justificada
                ? 'Para ausencias por una razón válida (médica, familiar u otra). Puede ser de días pasados, de hoy o futuros. '
                    .'Los días lectivos del rango quedan como Justificado y las ausencias ya registradas en él pasan a Justificado; '
                    .'los días en que llegó (Presente o Tarde) no cambian. No cuentan en las métricas. Debe quedar dentro de un bimestre.'
                : 'Los días lectivos del rango quedan como Suspendido: no cuentan como ausencias ni en las métricas. No se puede suspender en fechas pasadas ni entre dos bimestres.')
            ->modalSubmitActionLabel($justificada ? 'Registrar permiso' : 'Suspender')
            ->modalWidth('2xl')
            ->fillForm(function (array $arguments) use ($justificada) {
                $solicitud = ! $justificada && filled($arguments['solicitud'] ?? null) ? app(Servicio::class)->solicitud((int) $arguments['solicitud']) : null;

                return [
                    'solicitud' => $solicitud['id'] ?? null,
                    'estudiante' => $solicitud['id_estudiante'] ?? null,
                    'fecha_inicio' => now()->toDateString(),
                    'fecha_fin' => null,
                ];
            })
            ->schema([
                Hidden::make('solicitud'),
                Text::make(function (Get $get) {
                    $s = app(Servicio::class)->solicitud((int) $get('solicitud'));

                    return $s ? "Por la incidencia «{$s['categoria']}» del ".Carbon::parse($s['fecha'])->format('d/m/Y').', ya aprobada.' : '';
                })->visible(fn (Get $get) => filled($get('solicitud'))),
                Select::make('estudiante')
                    ->label('Estudiante')
                    ->placeholder('Busque por nombre o código')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => collect(mb_strlen(trim($search)) < 2 ? [] : app(PlantillasService::class)->buscarEstudiantes($search))
                        ->where('activo', true)
                        ->mapWithKeys(fn (array $e) => [$e['id'] => $e['nombre'].' ('.$e['codigo'].')'.($e['seccion'] ? ' · '.$e['seccion'] : '')])
                        ->all())
                    ->getOptionLabelUsing(fn ($value) => app(Servicio::class)->etiquetaEstudiante((int) $value))
                    ->disabled(fn (Get $get) => filled($get('solicitud')))
                    ->dehydrated()
                    ->required()
                    ->live(),
                Select::make('motivo')
                    ->label('Motivo')
                    ->options(array_combine(Servicio::MOTIVOS, Servicio::MOTIVOS))
                    ->required()
                    ->visible($justificada),
                Text::make(fn (Get $get) => $this->textoLimites($get('estudiante'), $get('fecha_inicio'), $get('fecha_fin'), $justificada))
                    ->visible(fn (Get $get) => filled($get('estudiante'))),
                DatePicker::make('fecha_inicio')
                    ->label('Desde')
                    ->minDate(fn () => $justificada ? null : now()->toDateString())
                    ->required()
                    ->live(),
                DatePicker::make('fecha_fin')
                    ->label($justificada ? 'Hasta (último día del permiso)' : 'Hasta (último día suspendido)')
                    ->minDate(fn (Get $get) => $get('fecha_inicio') ?: now()->toDateString())
                    ->maxDate(fn (Get $get) => $this->limites($get('estudiante'), $get('fecha_inicio'))['fin'] ?? null)
                    ->required()
                    ->live(),
                Textarea::make('comentario')
                    ->label('Comentario')
                    ->helperText($justificada
                        ? 'Obligatorio: la razón del permiso (por ejemplo, la constancia médica). Queda en el historial y en la bitácora.'
                        : 'Obligatorio. Queda en el historial y en la bitácora.')
                    ->required()
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(function (array $data, Action $action) use ($tipo, $justificada) {
                try {
                    $fila = app(ProcedimientosService::class)->registrarSuspension(
                        (int) $data['estudiante'], $data['fecha_inicio'], $data['fecha_fin'], $data['comentario'],
                        ! $justificada && filled($data['solicitud'] ?? null) ? (int) $data['solicitud'] : null,
                        $tipo,
                        $justificada ? $data['motivo'] : null,
                    )[0] ?? [];
                } catch (ProcedimientoException $e) {
                    $e->notificar();
                    $action->halt();
                }

                $this->solicitud = null;
                $dias = (int) ($fila['Dias_lectivos'] ?? 0);
                $cambiadas = (int) ($fila['Dias_justificados'] ?? 0);

                Notification::make()
                    ->title($justificada ? 'Permiso justificado registrado' : 'Estudiante suspendido')
                    ->body('Del '.Carbon::parse($data['fecha_inicio'])->format('d/m/Y').' al '.Carbon::parse($data['fecha_fin'])->format('d/m/Y')
                        .' ('.($dias === 1 ? '1 día lectivo' : "{$dias} días lectivos").').'
                        .($justificada && $cambiadas > 0 ? ' '.($cambiadas === 1 ? '1 día ya registrado quedó' : "{$cambiadas} días ya registrados quedaron").' como Justificado.' : ''))
                    ->success()
                    ->send();

                if (! $justificada && PlantillasIncidencia::canAccess() && filled($fila['ID_suspension'] ?? null)) {
                    $this->replaceMountedAction('despuesDeSuspender', [
                        'suspension' => (int) $fila['ID_suspension'],
                        'solicitud' => filled($data['solicitud'] ?? null) ? (int) $data['solicitud'] : null,
                    ]);
                }
            });
    }

    /** Después de registrar: ir a Plantillas con todo cargado o quedarse aquí. */
    public function despuesDeSuspenderAction(): Action
    {
        return Action::make('despuesDeSuspender')
            ->modalHeading('¿Hacer el documento de la suspensión?')
            ->modalDescription('En Plantillas de incidencias se llenan los datos del estudiante, la categoría de la falta y la información de la suspensión.')
            ->modalIcon('heroicon-o-document-text')
            ->modalSubmitActionLabel('Ir a Plantillas')
            ->modalCancelActionLabel('Ahora no')
            ->action(fn (array $arguments) => $this->redirect(self::urlPlantillas((int) $arguments['suspension'], $arguments['solicitud'] ?? null)));
    }

    protected function accionLevantar(): Action
    {
        return Action::make('levantar')
            ->label(fn (SuspensionEstudiante $record) => $record->Fecha_inicio->isFuture() ? 'Anular' : 'Levantar')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->visible(fn (SuspensionEstudiante $record) => $record->Estado === 1 && $record->Fecha_fin->toDateString() >= now()->toDateString())
            ->modalHeading(fn (SuspensionEstudiante $record) => ($record->Tipo === Servicio::JUSTIFICADA ? 'Levantar el permiso de ' : 'Levantar la suspensión de ')
                ."{$record->Nombre} {$record->Apellido}")
            ->modalDescription(fn (SuspensionEstudiante $record) => $record->Tipo === Servicio::JUSTIFICADA
                ? 'Indique desde qué día regresa. Si el permiso aún no empezaba, queda anulado. Los días ya cerrados como Justificado no cambian.'
                : 'Indique desde qué día regresa. Si la suspensión aún no empezaba, queda anulada. Los días ya cerrados como Suspendido no cambian.')
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(fn (SuspensionEstudiante $record) => [
                'regreso' => max(now()->toDateString(), $record->Fecha_inicio->toDateString()),
            ])
            ->schema(fn (SuspensionEstudiante $record) => [
                DatePicker::make('regreso')
                    ->label('Regresa el')
                    ->minDate(now()->toDateString())
                    ->maxDate($record->Fecha_fin->toDateString())
                    ->required(),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, SuspensionEstudiante $record, Action $action) {
                try {
                    $fila = app(ProcedimientosService::class)->levantarSuspension((int) $record->ID_suspension, $data['regreso'], $data['motivo'])[0] ?? [];
                } catch (ProcedimientoException $e) {
                    $e->notificar();
                    $action->halt();
                }

                Notification::make()
                    ->title(match ([$record->Tipo === Servicio::JUSTIFICADA, (int) ($fila['Estado'] ?? 1) === 2]) {
                        [true, true] => 'Permiso anulado',
                        [true, false] => 'Permiso levantado',
                        [false, true] => 'Suspensión anulada',
                        default => 'Suspensión levantada',
                    })
                    ->body((int) ($fila['Estado'] ?? 1) === 2 ? null : 'Ahora termina el '.Carbon::parse($fila['Fecha_fin'])->format('d/m/Y').'.')
                    ->success()
                    ->send();
            });
    }

    /** @return array{unidad: ?int, inicio: ?string, fin: ?string, id_jornada: int, seccion: string, jornada: string, fin_inscripcion: string}|null */
    protected function limites(mixed $estudiante, mixed $inicio): ?array
    {
        if (blank($estudiante)) {
            return null;
        }

        $limites = app(Servicio::class)->bimestreDeEstudiante((int) $estudiante, (string) ($inicio ?: now()->toDateString()));

        if ($limites && $limites['fin'] && $limites['fin_inscripcion'] < $limites['fin']) {
            $limites['fin'] = $limites['fin_inscripcion'];
        }

        return $limites;
    }

    /** Sección, bimestre en que cae el inicio y días lectivos del rango, para ver los límites antes de guardar. */
    protected function textoLimites(mixed $estudiante, mixed $inicio, mixed $fin, bool $justificada = false): string
    {
        $l = $this->limites($estudiante, $inicio);
        $f = fn (?string $d) => $d ? Carbon::parse($d)->format('d/m/Y') : '?';

        if (! $l) {
            return 'El estudiante no tiene inscripción vigente en esa fecha.';
        }

        if (! $l['unidad']) {
            return "{$l['seccion']}, jornada {$l['jornada']}. Esa fecha está fuera de los bimestres configurados de la jornada.";
        }

        $texto = "{$l['seccion']}, jornada {$l['jornada']}. La fecha de inicio cae en el bimestre {$l['unidad']} "
            ."(del {$f($l['inicio'])} al {$f($l['fin'])}): ".($justificada ? 'el permiso' : 'la suspensión')." debe terminar a más tardar el {$f($l['fin'])}.";

        if (filled($inicio) && filled($fin) && $fin >= $inicio) {
            $dias = app(Servicio::class)->diasLectivos($l['id_jornada'], (string) $inicio, (string) $fin);
            $texto .= ' Quedarían '.($dias === 1 ? '1 día lectivo' : "{$dias} días lectivos").($justificada ? ' como Justificado.' : ' como Suspendido.');
        }

        if ($vigente = app(Servicio::class)->vigente((int) $estudiante)) {
            $texto .= ' Ya tiene '.($vigente->Tipo === Servicio::JUSTIFICADA ? 'un permiso' : 'una suspensión').' del '.$f($vigente->Fecha_inicio).' al '.$f($vigente->Fecha_fin).'.';
        }

        return $texto;
    }
}
