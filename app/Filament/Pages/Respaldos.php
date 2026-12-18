<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Models\User;
use App\Services\RespaldoService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Administración > Respaldos: los .zip guardados (base MySQL, archivos y
 * .env), con Crear respaldo ahora, Descargar y Eliminar. Restaurar solo se
 * puede desde la consola del servidor (php artisan respaldo:restaurar).
 */
class Respaldos extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Administración';

    protected static ?string $navigationLabel = 'Respaldos';

    protected static ?string $title = 'Respaldos';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'respaldos';

    /** Días sin respaldo a partir de los que se avisa. */
    public const DIAS_AVISO = 2;

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Mantenimiento);
    }

    public function getSubheading(): ?string
    {
        return 'Cada respaldo guarda la base de datos completa, las plantillas, los archivos cargados, el logo de los reportes y el .env.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('crear')
                ->label('Crear respaldo ahora')
                ->icon('heroicon-o-plus')
                ->requiresConfirmation()
                ->modalHeading('Crear respaldo')
                ->modalDescription('Exporta la base de datos y comprime los archivos. Con una base grande puede tardar unos minutos; no cierre la página.')
                ->modalSubmitActionLabel('Crear')
                ->action(function () {
                    try {
                        $resultado = app(RespaldoService::class)->crear(User::actual()?->email ?? 'Usuario');
                    } catch (Throwable $e) {
                        Notification::make()->title('No se pudo crear el respaldo')->body($e->getMessage())->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()
                        ->title('Respaldo creado')
                        ->body($resultado['nombre'].' ('.RespaldoService::tamanoLegible($resultado['tamano']).').'
                            .($resultado['eliminados'] !== [] ? ' Se eliminaron '.count($resultado['eliminados']).' respaldos antiguos.' : ''))
                        ->success()
                        ->send();
                    $this->resetTable();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $servicio = app(RespaldoService::class);

        return $schema->components([
            Callout::make('No se encuentra mysqldump')
                ->description(fn () => 'Sin ese programa no se puede exportar la base. Instale el cliente de MySQL o indique su ruta en RESPALDOS_MYSQLDUMP del .env (en XAMPP: C:\xampp\mysql\bin\mysqldump.exe). Ahora se busca «'.config('respaldos.mysqldump').'».')
                ->danger()
                ->visible(fn () => $servicio->versionMysqldump() === null),
            Callout::make(fn () => $this->ultimo() ? 'El último respaldo es del '.Carbon::parse($this->ultimo()['fecha'])->translatedFormat('d/m/Y \a \l\a\s H:i') : 'Todavía no hay respaldos')
                ->description('El respaldo automático corre cada día si el servidor ejecuta el programador de tareas de Laravel (php artisan schedule:run cada minuto, o php artisan schedule:work). Revise que esté activo.')
                ->warning()
                ->visible(fn () => ! $this->ultimo() || Carbon::parse($this->ultimo()['fecha'])->lt(now()->subDays(self::DIAS_AVISO))),
            Section::make('Configuración')
                ->collapsible()
                ->collapsed()
                ->compact()
                ->columns(['default' => 1, 'md' => 2])
                ->components([
                    Text::make(fn () => 'Carpeta: '.$servicio->carpeta()),
                    Text::make(fn () => filled(config('respaldos.hora')) ? 'Respaldo automático: todos los días a las '.config('respaldos.hora').'.' : 'Respaldo automático: desactivado (RESPALDOS_HORA vacío).'),
                    Text::make(fn () => (int) config('respaldos.conservar') > 0 ? 'Se conservan los '.(int) config('respaldos.conservar').' más recientes; los anteriores se borran solos.' : 'Se conservan todos los respaldos.'),
                    Text::make(fn () => 'mysqldump: '.($servicio->versionMysqldump() ?? 'no encontrado')),
                    Text::make('Se cambia en el .env con RESPALDOS_RUTA, RESPALDOS_HORA, RESPALDOS_CONSERVAR, RESPALDOS_MYSQLDUMP y RESPALDOS_MYSQL. Guarde la carpeta en otro disco o cópiela fuera del servidor: si el disco falla, se pierde con él.')
                        ->color('gray'),
                ]),
            Section::make('Cómo restaurar un respaldo')
                ->collapsible()
                ->collapsed()
                ->compact()
                ->components([
                    Text::make('Se hace en la consola del servidor, desde la carpeta del sistema, para que nadie lo ejecute por error desde el navegador. Borra la base actual y la reemplaza por la del respaldo; antes guarda un respaldo del estado actual.'),
                    Text::make('php artisan respaldo:restaurar respaldo_AAAA-MM-DD_HHMMSS.zip')->fontFamily('mono'),
                    Text::make('Opciones: --usuario=root (si el usuario de la app no puede borrar y crear la base; pide la contraseña), --solo-base (sin los archivos), --con-env (también el .env, por ejemplo en un servidor nuevo). Después reconstruya Neo4j con php artisan neo4j:sincronizar --desde-cero.')
                        ->color('gray'),
                ]),
            EmbeddedTable::make(),
        ]);
    }

    /** @return array{nombre: string, fecha: string, tamano: int, origen: ?string}|null */
    protected function ultimo(): ?array
    {
        return app(RespaldoService::class)->lista()[0] ?? null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn () => array_map(fn (array $r) => ['key' => $r['nombre']] + $r, app(RespaldoService::class)->lista()))
            ->paginated(false)
            ->emptyStateHeading('No hay respaldos')
            ->emptyStateDescription('Cree el primero con Crear respaldo ahora.')
            ->emptyStateIcon('heroicon-o-archive-box')
            ->columns([
                TextColumn::make('fecha')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->description(fn (array $record) => Carbon::parse($record['fecha'])->diffForHumans()),
                TextColumn::make('nombre')->label('Archivo')->fontFamily('mono'),
                TextColumn::make('tamano')->label('Tamaño')->formatStateUsing(fn (int $state) => RespaldoService::tamanoLegible($state)),
                TextColumn::make('origen')
                    ->label('Creado por')
                    ->placeholder('—')
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'Programado' => 'Automático',
                        'Comando' => 'Consola',
                        default => $state,
                    }),
            ])
            ->recordActions([
                Action::make('descargar')
                    ->label('Descargar')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (array $record) => route('filament.admin.respaldos.descargar', ['archivo' => $record['nombre']]))
                    ->extraAttributes(['download' => true]),
                Action::make('eliminar')
                    ->label('Eliminar')
                    ->iconButton()
                    ->tooltip('Eliminar')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record) => 'Eliminar '.$record['nombre'])
                    ->modalDescription('El archivo se borra de la carpeta de respaldos y no se puede recuperar.')
                    ->modalSubmitActionLabel('Eliminar')
                    ->action(function (array $record) {
                        try {
                            app(RespaldoService::class)->eliminar($record['nombre'], User::actual()?->email ?? 'Usuario');
                        } catch (Throwable $e) {
                            Notification::make()->title('No se pudo eliminar')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Respaldo eliminado')->success()->send();
                        $this->resetTable();
                    }),
            ]);
    }
}
