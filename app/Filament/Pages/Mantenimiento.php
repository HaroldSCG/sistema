<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Models\User;
use App\Services\MantenimientoService;
use App\Support\Alcance;
use App\Support\IntercalacionBd;
use App\Support\RendimientoServidor;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;

/**
 * Administración > Mantenimiento: si el programador de eventos de MySQL
 * está encendido, los eventos ev_* y su última ejecución, el último cierre
 * por jornada y el último mantenimiento ejecutado desde la app. Ejecutar
 * mantenimiento → sp_mantenimiento, lo mismo que ev_mantenimiento cada hora.
 */
class Mantenimiento extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Administración';

    protected static ?string $navigationLabel = 'Mantenimiento';

    protected static ?string $title = 'Mantenimiento';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'mantenimiento';

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Mantenimiento);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ejecutar')
                ->label('Ejecutar mantenimiento')
                ->icon('heroicon-o-play')
                ->requiresConfirmation()
                ->modalHeading('Ejecutar mantenimiento')
                ->modalDescription('Cierra al 31 de diciembre las inscripciones y asignaciones abiertas de años anteriores, sincroniza el estado de las asignaciones con sus fechas y crea el punteo de 10 de los bimestres ya iniciados. Se puede repetir: no duplica nada.')
                ->modalSubmitActionLabel('Ejecutar')
                ->action(function () {
                    try {
                        $resultado = app(MantenimientoService::class)->ejecutar();
                    } catch (ProcedimientoException $e) {
                        $e->notificar();

                        return;
                    }

                    Notification::make()
                        ->title('Mantenimiento ejecutado')
                        ->body(MantenimientoService::resumen($resultado))
                        ->success()
                        ->send();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $servicio = app(MantenimientoService::class);

        return $schema->components([
            Callout::make('El programador de eventos de MySQL está apagado')
                ->description('Mientras event_scheduler esté en OFF no se cierran los días ni corre el mantenimiento horario. Actívelo en MySQL con SET GLOBAL event_scheduler = ON y en la configuración del servidor (event_scheduler=ON en my.cnf) para que sobreviva a un reinicio.')
                ->danger()
                ->visible(fn () => ! $servicio->programadorEncendido()),
            Callout::make('El programador de eventos de MySQL está encendido')
                ->description('Los días se cierran solos al terminar cada jornada y el mantenimiento corre cada hora.')
                ->success()
                ->visible(fn () => $servicio->programadorEncendido()),
            Callout::make(fn () => 'Los eventos de MySQL guardan la hora en '.MantenimientoService::textoZona((int) $servicio->minutosZonaEventos()))
                ->description('La app trabaja con la hora de Guatemala (UTC-06:00), así que los cierres automáticos y el mantenimiento quedan registrados con otra hora y la sincronización con Neo4j tiene que releer filas. Configure default-time-zone=\'-06:00\' en la configuración de MySQL (my.cnf) y reinícielo, o ejecute SET GLOBAL time_zone = \'-06:00\'.')
                ->warning()
                ->visible(fn () => ! in_array($servicio->minutosZonaEventos(), [null, -360], true)),
            Callout::make('Hay objetos de la base con otra intercalación')
                ->description('La base, sus tablas, procedimientos y triggers deben usar '.IntercalacionBd::INTERCALACION.', como Laravel. Con otra, algunas operaciones fallan con el error 1267 (Illegal mix of collations). Ejecute php artisan bd:intercalacion en el servidor para corregirlo.')
                ->danger()
                ->visible(fn () => ! app(IntercalacionBd::class)->enOrden()),
            Section::make('Eventos programados')
                ->description('Hora del servidor MySQL.')
                ->components([
                    RepeatableEntry::make('eventos')
                        ->hiddenLabel()
                        ->state(fn () => $servicio->eventos())
                        ->placeholder('El usuario de la app no puede ver los eventos (le falta el permiso EVENT). Revíselos en MySQL con SHOW EVENTS.')
                        ->table([
                            TableColumn::make('Evento'),
                            TableColumn::make('Qué hace'),
                            TableColumn::make('Frecuencia'),
                            TableColumn::make('Estado'),
                            TableColumn::make('Última ejecución'),
                        ])
                        ->schema([
                            TextEntry::make('Evento')->fontFamily('mono'),
                            TextEntry::make('Descripcion')->placeholder('—'),
                            TextEntry::make('Cada'),
                            TextEntry::make('Estado')->badge()->color(fn (string $state) => $state === 'Activo' ? 'success' : 'danger'),
                            TextEntry::make('Ultima')->dateTime('d/m/Y H:i')->placeholder('Nunca'),
                        ]),
                ]),
            Section::make('Último cierre por jornada')
                ->headerActions([
                    Action::make('cierres')
                        ->label('Ir a Cierres')
                        ->link()
                        ->url(fn () => CierresAsistencia::getUrl()),
                ])
                ->components([
                    RepeatableEntry::make('cierres')
                        ->hiddenLabel()
                        ->state(fn () => $servicio->ultimosCierres())
                        ->placeholder('No hay jornadas con días hábiles.')
                        ->table([
                            TableColumn::make('Jornada'),
                            TableColumn::make('Último día cerrado'),
                            TableColumn::make('Cuándo'),
                            TableColumn::make('Cerró'),
                            TableColumn::make('Días pasados sin cierre'),
                        ])
                        ->schema([
                            TextEntry::make('Nombre_jornada'),
                            TextEntry::make('Fecha')->date('D d/m/Y')->placeholder('Nunca'),
                            TextEntry::make('Fecha_cierre')->dateTime('d/m/Y H:i')->placeholder('—'),
                            TextEntry::make('Usuario_cierre')->placeholder('—'),
                            TextEntry::make('Sin_cierre')->color(fn (int $state) => $state > 0 ? 'danger' : 'success'),
                        ]),
                ]),
            Section::make('Rendimiento del servidor')
                ->description('Si todas las páginas tardan segundos en abrir, casi siempre es uno de estos ajustes de PHP.')
                ->collapsible()
                ->collapsed(fn () => collect(RendimientoServidor::revisiones())->every('Bien'))
                ->components([
                    RepeatableEntry::make('rendimiento')
                        ->hiddenLabel()
                        ->state(fn () => RendimientoServidor::revisiones())
                        ->table([
                            TableColumn::make('Ajuste'),
                            TableColumn::make('Estado')->width('10rem'),
                            TableColumn::make('Cómo corregirlo'),
                        ])
                        ->schema([
                            TextEntry::make('Ajuste'),
                            TextEntry::make('Estado')->badge()
                                ->color(fn (TextEntry $component) => ($component->getContainer()->getConstantState()['Bien'] ?? false) ? 'success' : 'warning'),
                            TextEntry::make('Como')->color('gray'),
                        ]),
                ]),
            Section::make('Último mantenimiento desde la app')
                ->columns(['default' => 1, 'md' => 3])
                ->components([
                    TextEntry::make('manual_fecha')
                        ->label('Cuándo')
                        ->state(fn () => ($m = $servicio->ultimoManual()) ? Carbon::parse($m['Fecha'])->translatedFormat('D d/m/Y H:i') : null)
                        ->placeholder('Aún no se ha ejecutado desde la app'),
                    TextEntry::make('manual_usuario')
                        ->label('Quién')
                        ->state(fn () => $servicio->ultimoManual()['Usuario'] ?? null)
                        ->placeholder('—'),
                    TextEntry::make('manual_resultado')
                        ->label('Qué hizo')
                        ->state(fn () => ($m = $servicio->ultimoManual()) ? MantenimientoService::resumen($m) : null)
                        ->placeholder('—'),
                ]),
        ]);
    }
}
