<?php

namespace App\Filament\Resources\EstudianteResource;

use App\Exceptions\ProcedimientoException;
use App\Models\Estudiante;
use App\Services\MatriculaService;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Support\ErroresBd;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Acciones de matrícula de un estudiante, compartidas por el listado y la
 * ficha: inscribir, trasladar y retirar (por sp_*) y activar o desactivar
 * (escritura directa al catálogo; el trigger impide desactivar con una
 * inscripción abierta).
 */
final class AccionesMatricula
{
    /** @return list<Action> */
    public static function todas(): array
    {
        return [
            self::inscribir(),
            self::trasladar(),
            self::retirar(),
            self::desactivar(),
            self::activar(),
        ];
    }

    public static function inscribir(): Action
    {
        return Action::make('inscribir')
            ->label('Inscribir')
            ->icon('heroicon-o-user-plus')
            ->color('success')
            ->visible(fn (Estudiante $record) => self::puede($record) && $record->Estado === 1 && ! self::tieneAbierta($record))
            ->modalHeading(fn (Estudiante $record) => "Inscribir a {$record->Nombre} {$record->Apellido}")
            ->modalSubmitActionLabel('Inscribir')
            ->fillForm(['fecha' => now()->toDateString()])
            ->schema([
                Select::make('seccion')
                    ->label('Sección')
                    ->options(fn () => app(SeccionesService::class)->opciones())
                    ->searchable()
                    ->required(),
                DatePicker::make('fecha')
                    ->label('Fecha de inicio')
                    ->helperText('Debe estar dentro del año de la sección.')
                    ->required(),
                TextInput::make('observacion')
                    ->label('Observación')
                    ->maxLength(255),
            ])
            ->action(function (array $data, Estudiante $record, Action $action) {
                $fila = self::llamar($action, fn (ProcedimientosService $sp) => $sp->inscribirEstudiante(
                    $record->ID_estudiante, (int) $data['seccion'], $data['fecha'], $data['observacion'] ?: null,
                ));

                Notification::make()
                    ->title(($fila['Tipo_ingreso'] ?? '') === 'REINGRESO' ? 'Reingreso registrado' : 'Estudiante inscrito')
                    ->body($fila['Grado_seccion_texto'] ?? null)
                    ->success()
                    ->send();
            });
    }

    public static function trasladar(): Action
    {
        return Action::make('trasladar')
            ->label('Trasladar')
            ->icon('heroicon-o-arrows-right-left')
            ->color('info')
            ->visible(fn (Estudiante $record) => self::puede($record) && $record->Estado === 1 && self::tieneVigente($record))
            ->modalHeading(fn (Estudiante $record) => "Trasladar a {$record->Nombre} {$record->Apellido}")
            ->modalDescription(fn (Estudiante $record) => 'Sección actual: '.self::matricula()->vigente($record)?->Grado_seccion_texto
                .'. Su inscripción termina el día anterior al traslado.')
            ->modalSubmitActionLabel('Trasladar')
            ->fillForm(['fecha' => now()->toDateString()])
            ->schema([
                Select::make('seccion')
                    ->label('Sección destino')
                    ->options(function (Estudiante $record) {
                        $actual = self::matricula()->vigente($record);

                        return $actual ? app(SeccionesService::class)->opciones((int) $actual->Anio, (int) $actual->ID_gradoseccion) : [];
                    })
                    ->searchable()
                    ->required(),
                DatePicker::make('fecha')
                    ->label('Fecha del traslado')
                    ->helperText('Primer día en la sección nueva.')
                    ->required(),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, Estudiante $record, Action $action) {
                $fila = self::llamar($action, fn (ProcedimientosService $sp) => $sp->trasladarEstudiante(
                    $record->ID_estudiante, (int) $data['seccion'], $data['fecha'], $data['motivo'],
                ));

                Notification::make()
                    ->title('Traslado registrado')
                    ->body($fila['Grado_seccion_texto'] ?? null)
                    ->success()
                    ->send();
            });
    }

    public static function retirar(): Action
    {
        return Action::make('retirar')
            ->label('Retirar')
            ->icon('heroicon-o-arrow-right-start-on-rectangle')
            ->color('danger')
            ->visible(fn (Estudiante $record) => self::puede($record) && self::tieneAbierta($record))
            ->modalHeading(fn (Estudiante $record) => "Retirar a {$record->Nombre} {$record->Apellido}")
            ->modalDescription('Cierra su inscripción con la fecha indicada como último día. No puede haber asistencias ni incidencias después.')
            ->modalSubmitActionLabel('Retirar')
            ->fillForm(['fecha' => now()->toDateString(), 'desactivar' => false])
            ->schema([
                DatePicker::make('fecha')
                    ->label('Último día')
                    ->required(),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->maxLength(255),
                Toggle::make('desactivar')
                    ->label('Desactivar al estudiante')
                    ->helperText('Solo si la fecha de retiro no es futura.'),
            ])
            ->action(function (array $data, Estudiante $record, Action $action) {
                self::llamar($action, fn (ProcedimientosService $sp) => $sp->retirarEstudiante(
                    $record->ID_estudiante, $data['fecha'], $data['motivo'], (bool) $data['desactivar'],
                ));

                Notification::make()
                    ->title('Retiro registrado')
                    ->body('Último día: '.Carbon::parse($data['fecha'])->format('d/m/Y').($data['desactivar'] ? '. Quedó inactivo.' : '.'))
                    ->success()
                    ->send();
            });
    }

    public static function desactivar(): Action
    {
        return Action::make('desactivar')
            ->label('Desactivar')
            ->icon('heroicon-o-pause-circle')
            ->color('gray')
            ->visible(fn (Estudiante $record) => self::puede($record) && $record->Estado === 1 && ! self::tieneAbierta($record))
            ->requiresConfirmation()
            ->modalDescription('Un estudiante inactivo no se puede inscribir hasta activarlo de nuevo.')
            ->action(function (Estudiante $record) {
                ErroresBd::capturar(fn () => $record->update(['Estado' => 2]));
                Notification::make()->title('Estudiante desactivado')->success()->send();
            });
    }

    public static function activar(): Action
    {
        return Action::make('activar')
            ->label('Activar')
            ->icon('heroicon-o-play-circle')
            ->color('success')
            ->visible(fn (Estudiante $record) => self::puede($record) && $record->Estado === 2)
            ->requiresConfirmation()
            ->action(function (Estudiante $record) {
                ErroresBd::capturar(fn () => $record->update(['Estado' => 1]));
                Notification::make()->title('Estudiante activado')->success()->send();
            });
    }

    /**
     * Llama un sp_* y devuelve su primera fila; si falla, notifica el
     * mensaje del procedimiento y deja el modal abierto.
     *
     * @param  callable(ProcedimientosService): array  $llamada
     * @return array<string, mixed>
     */
    private static function llamar(Action $action, callable $llamada): array
    {
        try {
            return $llamada(app(ProcedimientosService::class))[0] ?? [];
        } catch (ProcedimientoException $e) {
            $e->notificar();
            $action->halt();
        }
    }

    /** Usa la columna que agrega el listado si está; si no, consulta. */
    private static function tieneAbierta(Estudiante $estudiante): bool
    {
        return array_key_exists('Abierta', $estudiante->getAttributes())
            ? (bool) $estudiante->Abierta
            : (bool) self::matricula()->abierta($estudiante);
    }

    private static function tieneVigente(Estudiante $estudiante): bool
    {
        return array_key_exists('Seccion_vigente', $estudiante->getAttributes())
            ? filled($estudiante->Seccion_vigente)
            : (bool) self::matricula()->vigente($estudiante);
    }

    private static function puede(Estudiante $estudiante): bool
    {
        return Gate::allows('matricular', $estudiante);
    }

    private static function matricula(): MatriculaService
    {
        return app(MatriculaService::class);
    }
}
