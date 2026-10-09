<?php

namespace App\Filament\Resources;

use App\Exceptions\ProcedimientoException;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Pages\BimestresJornada;
use App\Filament\Resources\CicloEscolarResource\Pages;
use App\Models\CicloEscolar;
use App\Services\CalendarioService;
use App\Services\ProcedimientosService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Calendario académico > Años académicos. Un año se crea con
 * sp_crear_anio_academico (año + 4 bimestres + filas por jornada) y no se
 * edita ni elimina.
 */
class CicloEscolarResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = CicloEscolar::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Calendario académico';

    protected static ?string $navigationLabel = 'Años académicos';

    protected static ?string $modelLabel = 'año académico';

    protected static ?string $pluralModelLabel = 'años académicos';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'anios-academicos';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('Anio', 'desc')
            ->columns([
                TextColumn::make('Anio')->label('Año')->sortable(),
                TextColumn::make('bimestres')
                    ->label('Bimestres con fechas por jornada')
                    ->state(fn (CicloEscolar $record) => app(CalendarioService::class)
                        ->progresoBimestres((int) $record->Anio)
                        ->map(fn ($fila) => "{$fila->Nombre_jornada}: {$fila->Configurados}/4")
                        ->all())
                    ->badge()
                    ->color(fn (string $state) => str_ends_with($state, '4/4') ? 'success' : (str_ends_with($state, ' 0/4') ? 'gray' : 'warning')),
                TextColumn::make('Fecha_creacion')->label('Creado')->dateTime('d/m/Y H:i'),
            ])
            ->recordActions([
                Action::make('bimestres')
                    ->label('Bimestres')
                    ->icon('heroicon-o-calendar-days')
                    ->url(fn (CicloEscolar $record) => BimestresJornada::getUrl(['anio' => $record->Anio])),
                Action::make('reparar')
                    ->label('Reparar filas')
                    ->tooltip('Crear las filas de fechas que falten por jornada')
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Crea las filas de fechas que falten para alguna jornada en este año. No cambia las fechas ya configuradas.')
                    ->action(function (CicloEscolar $record, Action $action) {
                        try {
                            $resultado = app(ProcedimientosService::class)->generarPeriodosJornada((int) $record->Anio);
                        } catch (ProcedimientoException $e) {
                            $e->notificar();
                            $action->halt();
                        }

                        $creadas = (int) ($resultado[0]['Filas_creadas'] ?? 0);

                        Notification::make()
                            ->title($creadas > 0 ? "Se crearon {$creadas} filas de jornada" : 'No faltaba ninguna fila')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCiclosEscolares::route('/'),
        ];
    }
}
