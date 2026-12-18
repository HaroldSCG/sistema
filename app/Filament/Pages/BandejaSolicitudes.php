<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Filament\Resources\CategoriaIncidenciaResource;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Models\SolicitudActitudinal;
use App\Models\User;
use App\Services\ActitudinalService;
use App\Services\PlantillasService;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Control actitudinal > Bandeja de solicitudes: pendientes por fecha de la
 * incidencia, con el punteo actual y en cuánto quedaría. Aprobar o
 * Rechazar (comentario obligatorio) → sp_resolver_incidencia_actitudinal.
 * Con el filtro de estado sirve también de historial. Al aprobar una
 * falta (menor, moderada o grave) se pregunta qué sigue: suspender al
 * estudiante (Suspensiones con sus datos) o solo hacer el documento en
 * Plantillas de incidencias. "Suspender" y "Documento" lo vuelven a abrir.
 */
class BandejaSolicitudes extends Page implements HasTable
{
    use InteractsWithTable;

    public const ESTADOS = [1 => 'Pendiente', 2 => 'Aprobada', 3 => 'Rechazada'];

    /** La última falta aprobada en esta página, para el paso siguiente. */
    public ?int $solicitudAprobada = null;

    protected static string|\UnitEnum|null $navigationGroup = 'Control actitudinal';

    protected static ?string $navigationLabel = 'Bandeja de solicitudes';

    protected static ?string $title = 'Bandeja de solicitudes';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-stack';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'solicitudes-actitudinales';

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Incidencia);
    }

    public static function color(int $estado): string
    {
        return match ($estado) {
            1 => 'warning',
            2 => 'success',
            default => 'gray',
        };
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => SolicitudActitudinal::query()
                ->join('Estudiante as e', 'e.ID_estudiante', '=', 'Solicitud_actitudinal.ID_estudiante')
                ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 'Solicitud_actitudinal.ID_categoria')
                ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'Solicitud_actitudinal.ID_periodo')
                ->join('Historial_estudiante as h', 'h.ID_historial', '=', 'Solicitud_actitudinal.ID_historial')
                ->leftJoin('Actitudinal_est as a', fn ($j) => $j
                    ->on('a.ID_estudiante', '=', 'Solicitud_actitudinal.ID_estudiante')
                    ->on('a.ID_periodo', '=', 'Solicitud_actitudinal.ID_periodo'))
                ->select('Solicitud_actitudinal.*', 'e.Codigo_personal', 'e.Nombre', 'e.Apellido',
                    'c.Nombre_categoria', 'c.Nivel_severidad', 'c.Tipo_movimiento', 'p.Anio', 'p.Unidad', 'h.ID_gradoseccion')
                ->selectRaw('fn_texto_grado_seccion(h.ID_gradoseccion) AS Texto_seccion, COALESCE(a.Punteo_actual, 10.00) AS Punteo_actual'))
            ->defaultSort(fn (Builder $query) => $query
                ->orderBy('Solicitud_actitudinal.Fecha_incidencia')
                ->orderBy('Solicitud_actitudinal.ID_solicitud'))
            ->emptyStateHeading('No hay solicitudes con estos filtros')
            ->emptyStateIcon('heroicon-o-inbox')
            ->columns([
                TextColumn::make('Fecha_incidencia')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->description(fn (SolicitudActitudinal $record) => "Bimestre {$record->Unidad}")
                    ->sortable(),
                TextColumn::make('Apellido')
                    ->label('Estudiante')
                    ->formatStateUsing(fn (SolicitudActitudinal $record) => "{$record->Apellido}, {$record->Nombre}")
                    ->description(fn (SolicitudActitudinal $record) => "{$record->Codigo_personal} · {$record->Texto_seccion}")
                    ->searchable(['e.Codigo_personal', 'e.Nombre', 'e.Apellido'])
                    ->wrap(),
                TextColumn::make('Nombre_categoria')
                    ->label('Categoría')
                    ->description(fn (SolicitudActitudinal $record) => CategoriaIncidenciaResource::SEVERIDADES[$record->Nivel_severidad] ?? null)
                    ->wrap(),
                TextColumn::make('Puntos')
                    ->state(fn (SolicitudActitudinal $record) => ActitudinalService::formato($this->movimiento($record), true))
                    ->color(fn (SolicitudActitudinal $record) => $record->Tipo_movimiento === 'SUMA' ? 'success' : 'danger')
                    ->weight('bold'),
                TextColumn::make('Punteo_actual')
                    ->label('Punteo')
                    ->state(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 1
                        ? ActitudinalService::formato((float) $record->Punteo_actual).' → '.ActitudinalService::formato($this->quedaria($record))
                        : ActitudinalService::formato((float) $record->Punteo_actual))
                    ->color(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 1 && $this->fueraDeRango($record) ? 'danger' : null)
                    ->tooltip(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 1 && $this->fueraDeRango($record)
                        ? 'Saldría de 0–10: la base no permitirá aprobarla.'
                        : null),
                TextColumn::make('Descripcion')
                    ->label('Descripción')
                    ->description(fn (SolicitudActitudinal $record) => "Solicitó {$record->Usuario_solicitante}")
                    ->limit(100)
                    ->wrap(),
                TextColumn::make('Estado_solicitud')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => self::ESTADOS[$state] ?? $state)
                    ->color(fn (int $state) => self::color($state))
                    ->visible(fn () => ! $this->soloPendientes()),
                TextColumn::make('Usuario_resolucion')
                    ->label('Resolvió')
                    ->description(fn (SolicitudActitudinal $record) => $record->Comentario_resolucion)
                    ->placeholder('—')
                    ->wrap()
                    ->visible(fn () => ! $this->soloPendientes()),
            ])
            ->filters([
                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options(self::ESTADOS)
                    ->default(1)
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('Solicitud_actitudinal.Estado_solicitud', $v))),
                Filter::make('fechas')
                    ->schema([
                        DatePicker::make('desde')->label('Desde'),
                        DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->where('Solicitud_actitudinal.Fecha_incidencia', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->where('Solicitud_actitudinal.Fecha_incidencia', '<=', $d)))
                    ->indicateUsing(fn (array $data) => array_filter([
                        filled($data['desde'] ?? null) ? 'Desde '.Carbon::parse($data['desde'])->format('d/m/Y') : null,
                        filled($data['hasta'] ?? null) ? 'Hasta '.Carbon::parse($data['hasta'])->format('d/m/Y') : null,
                    ]))
                    ->columnSpan(2),
                SelectFilter::make('seccion')
                    ->label('Sección')
                    ->options(fn () => app(SeccionesService::class)->opciones((int) now()->year - 1) + app(SeccionesService::class)->opciones())
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('h.ID_gradoseccion', $v))),
                SelectFilter::make('categoria')
                    ->label('Categoría')
                    ->options(fn () => CategoriaIncidenciaActitudinal::query()->orderBy('Nombre_categoria')->pluck('Nombre_categoria', 'ID_categoria')->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('Solicitud_actitudinal.ID_categoria', $v))),
            ])
            ->filtersFormColumns(2)
            ->recordActions([
                $this->accionAprobar(),
                $this->accionRechazar(),
                Action::make('suspender')
                    ->label('Suspender')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 2 && $this->esFalta($record) && Suspensiones::canAccess())
                    ->url(fn (SolicitudActitudinal $record) => Suspensiones::getUrl(['solicitud' => $record->ID_solicitud])),
                Action::make('documento')
                    ->label('Documento')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->visible(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 2 && $this->llevaDocumento($record))
                    ->url(fn (SolicitudActitudinal $record) => PlantillasIncidencia::getUrl(['solicitud' => $record->ID_solicitud])),
            ])
            ->toolbarActions([
                BulkAction::make('aprobarVarias')
                    ->label('Aprobar')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->modalHeading('Aprobar las solicitudes seleccionadas')
                    ->modalDescription('Se aprueban una por una, de la más antigua a la más reciente. Las que dejarían el punteo fuera de 0–10 quedan pendientes.')
                    ->modalSubmitActionLabel('Aprobar')
                    ->schema([
                        Textarea::make('comentario')->label('Comentario (opcional, igual para todas)')->maxLength(255),
                    ])
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (array $data, Collection $records) => $this->aprobarVarias($records, $data['comentario'] ?? null)),
            ])
            ->checkIfRecordIsSelectableUsing(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 1);
    }

    protected function accionAprobar(): Action
    {
        return Action::make('aprobar')
            ->label('Aprobar')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 1)
            ->modalHeading(fn (SolicitudActitudinal $record) => "Aprobar: {$record->Nombre_categoria}")
            ->modalDescription(fn (SolicitudActitudinal $record) => "El punteo de {$record->Nombre} {$record->Apellido} en el bimestre {$record->Unidad} pasará de "
                .ActitudinalService::formato((float) $record->Punteo_actual).' a '.ActitudinalService::formato($this->quedaria($record)).'.'
                .($this->fueraDeRango($record) ? ' Eso sale de 0–10: la base no lo permitirá; rechácela.' : ''))
            ->modalSubmitActionLabel('Aprobar')
            ->schema([
                Textarea::make('comentario')->label('Comentario (opcional)')->maxLength(255),
            ])
            ->action(function (array $data, SolicitudActitudinal $record, Action $action) {
                $fila = $this->resolver($action, $record, true, $data['comentario'] ?? null);

                Notification::make()
                    ->title('Solicitud aprobada')
                    ->body("{$record->Nombre} {$record->Apellido} queda con ".ActitudinalService::formato((float) ($fila['Punteo_actual'] ?? 0)).' en el bimestre.')
                    ->success()
                    ->send();

                // Una falta lleva documento y puede llevar suspensión: se pregunta qué sigue.
                if ($this->esFalta($record)) {
                    $this->solicitudAprobada = (int) $record->ID_solicitud;
                    $this->replaceMountedAction('siguientePaso', ['solicitud' => (int) $record->ID_solicitud]);
                }
            });
    }

    protected function accionRechazar(): Action
    {
        return Action::make('rechazar')
            ->label('Rechazar')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (SolicitudActitudinal $record) => $record->Estado_solicitud === 1)
            ->modalHeading(fn (SolicitudActitudinal $record) => "Rechazar: {$record->Nombre_categoria}")
            ->modalDescription('El punteo no cambia. El motivo queda a la vista de quien la solicitó.')
            ->modalSubmitActionLabel('Rechazar')
            ->schema([
                Textarea::make('comentario')->label('Motivo del rechazo')->required()->maxLength(255),
            ])
            ->action(function (array $data, SolicitudActitudinal $record, Action $action) {
                $this->resolver($action, $record, false, $data['comentario']);

                Notification::make()->title('Solicitud rechazada')->success()->send();
            });
    }

    /** @return array<string, mixed> */
    protected function resolver(Action $action, SolicitudActitudinal $record, bool $aprobar, ?string $comentario): array
    {
        try {
            return app(ProcedimientosService::class)->resolverIncidenciaActitudinal($record->ID_solicitud, $aprobar, $comentario ?: null)[0] ?? [];
        } catch (ProcedimientoException $e) {
            $e->notificar();
            $action->halt();
        }
    }

    /** @param  Collection<int, SolicitudActitudinal>  $solicitudes */
    protected function aprobarVarias(Collection $solicitudes, ?string $comentario): void
    {
        $sp = app(ProcedimientosService::class);
        $aprobadas = 0;
        $errores = [];

        foreach ($solicitudes->sortBy(['Fecha_incidencia', 'ID_solicitud']) as $solicitud) {
            try {
                $sp->resolverIncidenciaActitudinal($solicitud->ID_solicitud, true, $comentario ?: null);
                $aprobadas++;
            } catch (ProcedimientoException $e) {
                $errores[] = "{$solicitud->Apellido}, {$solicitud->Nombre}: {$e->getMessage()}";
            }
        }

        Notification::make()
            ->title("{$aprobadas} de {$solicitudes->count()} solicitudes aprobadas")
            ->body($errores === [] ? null : implode("\n", array_slice($errores, 0, 5)))
            ->status($errores === [] ? 'success' : 'warning')
            ->persistent($errores !== [])
            ->send();
    }

    /**
     * Después de aprobar una falta: suspender al estudiante (abre
     * Suspensiones con sus datos) o solo hacer el documento en Plantillas,
     * como antes.
     */
    public function siguientePasoAction(): Action
    {
        return Action::make('siguientePaso')
            ->modalHeading('Incidencia aprobada. ¿Qué sigue?')
            ->modalDescription('Si la falta amerita suspensión, regístrela primero: después podrá hacer el documento con la información de la suspensión incluida.')
            ->modalIcon('heroicon-o-check-circle')
            ->modalIconColor('success')
            ->modalSubmitActionLabel('Suspender al estudiante')
            ->modalSubmitAction(fn (Action $action) => $action->color('danger')->visible(Suspensiones::canAccess()))
            ->extraModalFooterActions([
                Action::make('soloDocumento')
                    ->label('Solo hacer el documento')
                    ->color('gray')
                    ->visible(fn () => PlantillasIncidencia::canAccess())
                    ->url(fn () => PlantillasIncidencia::getUrl(['solicitud' => $this->solicitudAprobada])),
            ])
            ->modalCancelActionLabel('Cerrar')
            ->action(fn (array $arguments) => $this->redirect(Suspensiones::getUrl(['solicitud' => (int) ($arguments['solicitud'] ?? $this->solicitudAprobada)])));
    }

    /** Faltas (menor, moderada o grave): las que pueden llevar documento y suspensión. */
    protected function esFalta(SolicitudActitudinal $record): bool
    {
        return in_array($record->Nivel_severidad, PlantillasService::FALTAS, true);
    }

    /** Las faltas llevan documento; los reconocimientos no. */
    protected function llevaDocumento(SolicitudActitudinal $record): bool
    {
        return in_array($record->Nivel_severidad, PlantillasService::FALTAS, true) && PlantillasIncidencia::canAccess();
    }

    /** Con el filtro en Pendiente, el estado y quién resolvió sobran. */
    protected function soloPendientes(): bool
    {
        return (int) ($this->tableFilters['estado']['value'] ?? 0) === 1;
    }

    protected function movimiento(SolicitudActitudinal $record): float
    {
        return ActitudinalService::conSigno($record->Tipo_movimiento, $record->Puntos);
    }

    protected function quedaria(SolicitudActitudinal $record): float
    {
        return round((float) $record->Punteo_actual + $this->movimiento($record), 2);
    }

    protected function fueraDeRango(SolicitudActitudinal $record): bool
    {
        $punteo = $this->quedaria($record);

        return $punteo < 0 || $punteo > 10;
    }
}
