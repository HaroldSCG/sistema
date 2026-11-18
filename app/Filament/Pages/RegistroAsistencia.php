<?php

namespace App\Filament\Pages;

use App\Exports\RegistroAsistenciaExport;
use App\Filament\Acciones\AccionesAsistencia;
use App\Models\Jornada;
use App\Models\User;
use App\Models\Vistas\AsistenciaDetalle;
use App\Services\SeccionesService;
use App\Support\Alcance;
use App\Support\Suspensiones;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Asistencia > Registro de asistencia: v_asistencia_detalle con filtros.
 * Lo ven los roles de consulta y el docente guía (solo sus secciones, sin
 * acciones); corregir es de Superadmin, Administrador y Secretaría.
 */
class RegistroAsistencia extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';

    protected static ?string $navigationLabel = 'Registro de asistencia';

    protected static ?string $title = 'Registro de asistencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'registro-asistencia';

    public static function canAccess(): bool
    {
        return Alcance::veFichas(User::actual());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportar')
                ->label('Exportar a Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => app(RegistroAsistenciaExport::class)->descargar($this->getFilteredSortedTableQuery())),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    /** Detalle con los datos de corrección de Asistencia (el texto de la sección lo da el modelo). */
    public static function consulta(): Builder
    {
        $usuario = User::actual();

        return AsistenciaDetalle::query()
            ->join('Asistencia as a', 'a.ID_asistencia', '=', 'v_asistencia_detalle.ID_asistencia')
            ->select('v_asistencia_detalle.*', 'a.Observacion', 'a.Usuario_registro', 'a.Usuario_correccion', 'a.Motivo_correccion', 'a.Fecha_correccion')
            ->when(! Alcance::veTodo($usuario), fn (Builder $q) => $q->whereIn(
                'v_asistencia_detalle.ID_gradoseccion',
                Alcance::seccionesDocente($usuario) ?: [0],
            ));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => static::consulta())
            ->defaultSort(fn (Builder $query) => $query
                ->orderByDesc('v_asistencia_detalle.Fecha')
                ->orderBy('v_asistencia_detalle.Nombre_completo'))
            ->columns([
                TextColumn::make('Fecha')->date('D d/m/Y')->sortable(),
                TextColumn::make('Hora')->time('H:i')->placeholder('—'),
                TextColumn::make('Codigo_personal')->label('Código')->searchable(),
                TextColumn::make('Nombre_completo')->label('Estudiante')->searchable()->wrap(),
                TextColumn::make('Texto_seccion')->label('Sección')->wrap()->toggleable(),
                TextColumn::make('Nombre_jornada')->label('Jornada')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('Nombre_estado')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (string $state) => Suspensiones::colorEstado($state))
                    ->tooltip(fn (AsistenciaDetalle $record) => match ((int) $record->ID_estado) {
                        Suspensiones::ESTADO => 'Día de suspensión: no cuenta en las métricas.',
                        Suspensiones::ESTADO_JUSTIFICADO => 'Día de permiso justificado: no cuenta en las métricas.',
                        default => null,
                    }),
                TextColumn::make('Metodo_registro')->label('Método'),
                TextColumn::make('Bimestre')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('Justificada')->boolean()->falseIcon('heroicon-m-minus')->falseColor('gray')->toggleable(),
                TextColumn::make('Fecha_correccion')
                    ->label('Corregida')
                    ->dateTime('d/m H:i')
                    ->placeholder('—')
                    ->tooltip(fn (AsistenciaDetalle $record) => $record->Motivo_correccion
                        ? "{$record->Usuario_correccion}: {$record->Motivo_correccion}"
                        : null)
                    ->toggleable(),
                IconColumn::make('Dia_cerrado')->label('Día cerrado')->boolean()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('fechas')
                    ->schema([
                        // Abre en el último mes: sin rango, ordenar todo el historial tarda segundos.
                        DatePicker::make('desde')->label('Desde')->default(fn () => now()->subMonth()->toDateString()),
                        DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->where('v_asistencia_detalle.Fecha', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->where('v_asistencia_detalle.Fecha', '<=', $d)))
                    ->indicateUsing(fn (array $data) => array_filter([
                        filled($data['desde'] ?? null) ? 'Desde '.Carbon::parse($data['desde'])->format('d/m/Y') : null,
                        filled($data['hasta'] ?? null) ? 'Hasta '.Carbon::parse($data['hasta'])->format('d/m/Y') : null,
                    ]))
                    ->columnSpan(2),
                SelectFilter::make('jornada')
                    ->label('Jornada')
                    ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('v_asistencia_detalle.ID_jornada', $v))),
                SelectFilter::make('seccion')
                    ->label('Sección')
                    ->options(fn () => Alcance::veTodo(User::actual())
                        ? app(SeccionesService::class)->opciones((int) now()->year - 1) + app(SeccionesService::class)->opciones()
                        : array_intersect_key(app(SeccionesService::class)->opciones(), array_flip(Alcance::seccionesDocente(User::actual()))))
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('v_asistencia_detalle.ID_gradoseccion', $v))),
                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options([1 => 'Presente', 2 => 'Tarde', 3 => 'Ausente', Suspensiones::ESTADO => Suspensiones::NOMBRE, Suspensiones::ESTADO_JUSTIFICADO => Suspensiones::NOMBRE_JUSTIFICADO])
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('v_asistencia_detalle.ID_estado', $v))),
                SelectFilter::make('metodo')
                    ->label('Método')
                    ->options(['QR' => 'QR', 'Manual' => 'Manual', 'Sistema' => 'Sistema'])
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where('v_asistencia_detalle.Metodo_registro', $v))),
                TernaryFilter::make('corregida')
                    ->label('Corregida')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('a.Fecha_correccion'),
                        false: fn (Builder $q) => $q->whereNull('a.Fecha_correccion'),
                    ),
                TernaryFilter::make('justificada')
                    ->label('Justificada')
                    ->queries(
                        true: fn (Builder $q) => $q->where('v_asistencia_detalle.Justificada', 1),
                        false: fn (Builder $q) => $q->where('v_asistencia_detalle.Justificada', 0),
                    ),
            ])
            ->filtersFormColumns(2)
            ->recordActions([
                AccionesAsistencia::corregir(),
            ]);
    }
}
