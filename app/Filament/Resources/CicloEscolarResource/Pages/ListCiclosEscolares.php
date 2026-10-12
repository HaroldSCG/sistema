<?php

namespace App\Filament\Resources\CicloEscolarResource\Pages;

use App\Exceptions\ProcedimientoException;
use App\Filament\Resources\CicloEscolarResource;
use App\Models\CicloEscolar;
use App\Services\ProcedimientosService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListCiclosEscolares extends ListRecords
{
    protected static string $resource = CicloEscolarResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('crear')
                ->label('Crear año')
                ->icon('heroicon-o-plus')
                ->visible(fn () => CicloEscolarResource::canCreate())
                ->modalHeading('Crear año académico')
                ->modalDescription('Crea el año, sus 4 bimestres y una fila de fechas vacía por jornada. Las fechas se llenan después en Bimestres por jornada.')
                ->modalSubmitActionLabel('Crear')
                ->fillForm(fn () => ['anio' => ((int) CicloEscolar::max('Anio') ?: (int) now()->year - 1) + 1])
                ->schema([
                    TextInput::make('anio')
                        ->label('Año')
                        ->integer()
                        ->required()
                        ->minValue(2000)
                        ->maxValue(2100)
                        ->unique(table: 'Ciclo_escolar', column: 'Anio'),
                ])
                ->action(function (array $data, Action $action) {
                    try {
                        $resultado = app(ProcedimientosService::class)->crearAnioAcademico((int) $data['anio']);
                    } catch (ProcedimientoException $e) {
                        $e->notificar();
                        $action->halt();
                    }

                    $fila = $resultado[0] ?? [];

                    Notification::make()
                        ->title("Año {$data['anio']} creado")
                        ->body(sprintf(
                            '%d bimestres y %d filas de fechas por jornada. Configure las fechas en Bimestres por jornada.',
                            $fila['Bimestres'] ?? 4,
                            $fila['Periodos_jornada'] ?? 0,
                        ))
                        ->success()
                        ->send();
                }),
        ];
    }
}
