<?php

namespace App\Filament\Resources\DiaNoLaborableResource\Pages;

use App\Exceptions\ProcedimientoException;
use App\Filament\Resources\DiaNoLaborableResource;
use App\Filament\Resources\DiaNoLaborableResource\Widgets\CalendarioNoLaborable;
use App\Models\Jornada;
use App\Services\CalendarioService;
use App\Services\ProcedimientosService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;

class ListDiasNoLaborables extends ListRecords
{
    protected static string $resource = DiaNoLaborableResource::class;

    /** Valor del selector de jornada que significa "todas". */
    private const TODAS = 'todas';

    protected function getHeaderWidgets(): array
    {
        return [
            CalendarioNoLaborable::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('registrar')
                ->label('Registrar feriado o suspensión')
                ->icon('heroicon-o-plus')
                ->visible(fn () => DiaNoLaborableResource::canCreate())
                ->modalHeading('Registrar feriado o suspensión')
                ->modalDescription('Si el día estaba anulado, se vuelve a activar y se conserva el rastro de su última anulación.')
                ->modalSubmitActionLabel('Registrar')
                ->fillForm(['jornada' => self::TODAS, 'tipo' => 'FERIADO'])
                ->schema([
                    Select::make('jornada')
                        ->label('Jornada')
                        ->options(fn () => [self::TODAS => 'Todas las jornadas']
                            + Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all())
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live(),
                    DatePicker::make('fecha')
                        ->label('Fecha')
                        ->required()
                        ->live(),
                    Select::make('tipo')
                        ->label('Tipo')
                        ->options(DiaNoLaborableResource::TIPOS)
                        ->selectablePlaceholder(false)
                        ->required(),
                    TextInput::make('motivo')
                        ->label('Motivo')
                        ->required()
                        ->maxLength(255),
                    Callout::make('Ya hay asistencias registradas en esa fecha')
                        ->warning()
                        ->description(fn (Get $get) => sprintf(
                            'Hay %d registros de asistencia. Seguirán guardados, pero el día dejará de contar en las métricas mientras el feriado esté vigente.',
                            $this->asistencias($get),
                        ))
                        ->visible(fn (Get $get) => $this->asistencias($get) > 0),
                    Checkbox::make('confirmar')
                        ->label('Entiendo y quiero registrarlo igual')
                        ->accepted()
                        ->visible(fn (Get $get) => $this->asistencias($get) > 0),
                ])
                ->action(function (array $data, Action $action) {
                    try {
                        $resultado = app(ProcedimientosService::class)->registrarDiaNoLaborable(
                            $this->jornadaElegida($data['jornada']),
                            $data['fecha'],
                            $data['tipo'],
                            $data['motivo'],
                        );
                    } catch (ProcedimientoException $e) {
                        $e->notificar();
                        $action->halt();
                    }

                    $this->dispatch('calendario-actualizado');

                    $jornadas = (int) ($resultado[0]['Jornadas_afectadas'] ?? 0);

                    Notification::make()
                        ->title($jornadas === 1 ? 'Registrado en 1 jornada' : "Registrado en {$jornadas} jornadas")
                        ->success()
                        ->send();
                }),
        ];
    }

    protected function asistencias(Get $get): int
    {
        if (blank($get('fecha')) || blank($get('jornada'))) {
            return 0;
        }

        return app(CalendarioService::class)->asistenciasEnFecha($get('fecha'), $this->jornadaElegida($get('jornada')));
    }

    protected function jornadaElegida(int|string|null $valor): ?int
    {
        return $valor === self::TODAS || blank($valor) ? null : (int) $valor;
    }
}
