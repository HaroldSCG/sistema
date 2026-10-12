<?php

namespace App\Filament\Resources;

use App\Exceptions\ProcedimientoException;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\DiaNoLaborableResource\Pages;
use App\Filament\Resources\DiaNoLaborableResource\Widgets;
use App\Models\DiaNoLaborableJornada;
use App\Models\Jornada;
use App\Services\ProcedimientosService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Calendario académico > Feriados y suspensiones. La tabla es de solo
 * lectura: se registra con sp_registrar_dia_no_laborable y se anula con
 * sp_anular_dia_no_laborable, que además cierra los días pasados que
 * vuelven a ser lectivos.
 */
class DiaNoLaborableResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = DiaNoLaborableJornada::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Calendario académico';

    protected static ?string $navigationLabel = 'Feriados y suspensiones';

    protected static ?string $modelLabel = 'feriado o suspensión';

    protected static ?string $pluralModelLabel = 'feriados y suspensiones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sun';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'feriados';

    public const TIPOS = [
        'FERIADO' => 'Feriado',
        'SUSPENSION' => 'Suspensión',
    ];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('jornada'))
            ->defaultSort('Fecha', 'desc')
            ->columns([
                TextColumn::make('Fecha')->date('D d/m/Y')->sortable(),
                TextColumn::make('jornada.Nombre_jornada')->label('Jornada'),
                TextColumn::make('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::TIPOS[$state] ?? $state)
                    ->color(fn (string $state) => $state === 'FERIADO' ? 'info' : 'warning'),
                TextColumn::make('Motivo')->wrap(),
                TextColumn::make('Estado')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => $state === 1 ? 'Vigente' : 'Anulado')
                    ->color(fn (int $state) => $state === 1 ? 'success' : 'gray')
                    ->description(fn (DiaNoLaborableJornada $record) => $record->Estado === 2 && $record->Motivo_anulacion
                        ? "{$record->Motivo_anulacion} · {$record->Usuario_anulacion} · ".$record->Fecha_anulacion?->format('d/m/Y H:i')
                        : null),
            ])
            ->filters([
                SelectFilter::make('anio')
                    ->label('Año')
                    ->options(fn () => DiaNoLaborableJornada::query()
                        ->selectRaw('DISTINCT YEAR(Fecha) AS anio')
                        ->orderByDesc('anio')
                        ->pluck('anio', 'anio')
                        ->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $anio) => $q->whereYear('Fecha', $anio))),
                SelectFilter::make('ID_jornada')
                    ->label('Jornada')
                    ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all()),
                SelectFilter::make('Tipo')->options(self::TIPOS),
                SelectFilter::make('Estado')
                    ->options([1 => 'Vigente', 2 => 'Anulado'])
                    ->default(1),
            ])
            ->recordActions([
                Action::make('anular')
                    ->label('Anular')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (DiaNoLaborableJornada $record) => $record->Estado === 1)
                    ->modalHeading(fn (DiaNoLaborableJornada $record) => 'Anular '.mb_strtolower(self::TIPOS[$record->Tipo] ?? 'día').' del '.$record->Fecha->format('d/m/Y'))
                    ->modalDescription('Si la fecha ya pasó, el día vuelve a ser lectivo y se cierra en el acto: quienes no tengan registro quedan Ausentes.')
                    ->modalSubmitActionLabel('Anular')
                    ->schema([
                        Textarea::make('motivo')
                            ->label('Motivo de la anulación')
                            ->required()
                            ->maxLength(255),
                        Toggle::make('todas')
                            ->label('Anular en todas las jornadas que tienen este día'),
                    ])
                    ->action(function (array $data, DiaNoLaborableJornada $record, Action $action, $livewire) {
                        try {
                            $resultado = app(ProcedimientosService::class)->anularDiaNoLaborable(
                                $data['todas'] ? null : $record->ID_jornada,
                                $record->Fecha->toDateString(),
                                $data['motivo'],
                            );
                        } catch (ProcedimientoException $e) {
                            $e->notificar();
                            $action->halt();
                        }

                        $livewire->dispatch('calendario-actualizado');

                        $fila = $resultado[0] ?? [];
                        $anuladas = (int) ($fila['Jornadas_anuladas'] ?? 0);
                        $ausencias = (int) ($fila['Ausencias_generadas'] ?? 0);

                        Notification::make()
                            ->title($anuladas === 1 ? 'Día anulado en 1 jornada' : "Día anulado en {$anuladas} jornadas")
                            ->body($ausencias > 0
                                ? "Se cerró el día y se generaron {$ausencias} ausencias."
                                : 'No se generaron ausencias.')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function getWidgets(): array
    {
        return [
            Widgets\CalendarioNoLaborable::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDiasNoLaborables::route('/'),
        ];
    }
}
