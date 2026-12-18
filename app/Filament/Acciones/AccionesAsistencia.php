<?php

namespace App\Filament\Acciones;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Models\User;
use App\Services\ProcedimientosService;
use App\Support\Alcance;
use App\Support\Suspensiones;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Acciones de asistencia compartidas por Pasar lista y el Registro. Las
 * filas deben traer ID_asistencia, Hora y Observacion de Asistencia.
 */
final class AccionesAsistencia
{
    /** Corregir → sp_corregir_asistencia. Hora vacía = Ausente. */
    public static function corregir(): Action
    {
        return Action::make('corregir')
            ->label('Corregir')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            // Un día Suspendido o Justificado no se corrige: sale de la suspensión o el permiso.
            ->visible(fn (Model $record) => filled($record->ID_asistencia) && ! Suspensiones::esDiaDeSuspension($record) && self::puedeRegistrar())
            ->modalHeading('Corregir asistencia')
            ->modalDescription('La base decide Presente o Tarde según la hora y la jornada. Si hay una justificación pendiente, no se puede marcar Presente hasta resolverla.')
            ->modalSubmitActionLabel('Guardar corrección')
            ->fillForm(fn (Model $record) => [
                'hora' => $record->Hora ? substr((string) $record->Hora, 0, 5) : null,
                'observacion' => $record->Observacion,
            ])
            ->schema([
                TimePicker::make('hora')
                    ->label('Hora de llegada')
                    ->seconds(false)
                    ->helperText('Déjela vacía para marcar Ausente.'),
                Textarea::make('observacion')
                    ->label('Observación')
                    ->maxLength(255),
                Textarea::make('motivo')
                    ->label('Motivo de la corrección')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, Model $record, Action $action) {
                $fila = self::llamar($action, fn (ProcedimientosService $sp) => $sp->corregirAsistencia(
                    (int) $record->ID_asistencia,
                    filled($data['hora']) ? substr($data['hora'], 0, 5).':00' : null,
                    $data['observacion'] ?: null,
                    $data['motivo'],
                ));

                Notification::make()
                    ->title('Asistencia corregida: '.($fila['Estado'] ?? ''))
                    ->success()
                    ->send();
            });
    }

    public static function puedeRegistrar(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Asistencia);
    }

    /**
     * Llama un sp_* y devuelve su primera fila; si falla, notifica el
     * mensaje del procedimiento y deja el modal abierto.
     *
     * @param  callable(ProcedimientosService): array  $llamada
     * @return array<string, mixed>
     */
    public static function llamar(Action $action, callable $llamada): array
    {
        try {
            return $llamada(app(ProcedimientosService::class))[0] ?? [];
        } catch (ProcedimientoException $e) {
            $e->notificar();
            $action->halt();
        }
    }
}
