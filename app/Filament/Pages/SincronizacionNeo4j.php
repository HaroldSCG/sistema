<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\CargaDiferida;
use App\Models\User;
use App\Services\SincronizacionNeo4jService;
use App\Support\Alcance;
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
use Throwable;

/**
 * Administración > Sincronización Neo4j: si Neo4j responde y MySQL tiene
 * las vistas de exportación, cómo terminó la última sincronización, la
 * marca de agua de cada paso y cuánto hay en Neo4j. Sincronizar ahora
 * (incremental), Sincronización completa y Reconstruir desde cero hacen lo
 * mismo que el comando programado.
 */
class SincronizacionNeo4j extends Page
{
    use CargaDiferida;

    protected static string|\UnitEnum|null $navigationGroup = 'Administración';

    protected static ?string $navigationLabel = 'Sincronización Neo4j';

    protected static ?string $title = 'Sincronización Neo4j';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'sincronizacion-neo4j';

    /** Por petición: si Neo4j no responde, no se le vuelve a preguntar. */
    protected string|false|null $errorConexion = false;

    /** @var array<string, int>|null */
    protected ?array $conteos = null;

    /** @var list<array<string, mixed>>|null */
    protected ?array $marcas = null;

    /** @var array{0: ?array<string, mixed>}|null la última sincronización, leída una vez por petición */
    protected ?array $ultima = null;

    public static function canAccess(): bool
    {
        return Alcance::tieneRol(User::actual(), Alcance::ROLES_MANTENIMIENTO);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('incremental')
                ->label('Sincronizar ahora')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->sincronizar(false)),
            Action::make('completa')
                ->label('Sincronización completa')
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Sincronización completa')
                ->modalDescription('Vuelve a enviar todo desde MySQL, recalcula el calendario de todos los años y quita de Neo4j lo que ya no existe en MySQL. Tarda más que la incremental; corre sola cada noche a las 02:30.')
                ->modalSubmitActionLabel('Sincronizar todo')
                ->action(fn () => $this->sincronizar(true)),
            Action::make('desdeCero')
                ->label('Reconstruir desde cero')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->outlined()
                ->requiresConfirmation()
                ->modalHeading('Reconstruir Neo4j desde cero')
                ->modalDescription('Borra todo lo que hay en Neo4j y lo vuelve a cargar desde MySQL. Úselo si la sincronización falla porque Neo4j tiene datos de otra carga de MySQL. MySQL no se toca. Si MySQL se recargó, la sincronización lo detecta y hace esto sola.')
                ->modalSubmitActionLabel('Borrar y cargar todo')
                ->action(fn () => $this->sincronizar(true, desdeCero: true)),
        ];
    }

    protected function sincronizar(bool $completo, bool $desdeCero = false): void
    {
        set_time_limit(0);

        try {
            $resultado = app(SincronizacionNeo4jService::class)->ejecutar($completo, (string) User::actual()?->email, desdeCero: $desdeCero);
        } catch (Throwable $e) {
            Notification::make()->title('No se pudo sincronizar')->body($e->getMessage())->danger()->persistent()->send();

            return;
        }

        isset($resultado['omitido'])
            ? Notification::make()->title('Sincronización omitida')->body($resultado['omitido'])->warning()->send()
            : Notification::make()->title(match (true) {
                $desdeCero => 'Neo4j reconstruido desde cero',
                $completo => 'Sincronización completa terminada',
                default => 'Sincronización terminada',
            })
                ->body(SincronizacionNeo4jService::resumen($resultado['pasos'] ?? []))->success()->send();

        $this->errorConexion = false;
        $this->conteos = null;
        $this->marcas = null;
        $this->ultima = null;
    }

    public function content(Schema $schema): Schema
    {
        $servicio = app(SincronizacionNeo4jService::class);

        return $schema->components([
            Callout::make('No se puede conectar con Neo4j')
                ->description(fn () => $this->errorConexion().' Revise NEO4J_URL, NEO4J_USUARIO, NEO4J_CLAVE y NEO4J_BASE en el archivo .env del servidor y que Neo4j esté encendido (la app usa su API HTTP, puerto 7474).')
                ->danger()
                ->visible(fn () => $this->cargado && $this->errorConexion() !== null),
            Callout::make('Faltan las vistas de exportación en MySQL')
                ->description(fn () => 'El sincronizador lee las vistas v_neo4j_*. Instálelas una vez con: mysql -u root -p asistencia_qr < '.SincronizacionNeo4jService::ARCHIVO_EXPORTACION.'. Faltan: '.implode(', ', $servicio->vistasFaltantes()).'.')
                ->danger()
                ->visible(fn () => $servicio->vistasFaltantes() !== []),
            Section::make('Última sincronización')
                ->description('Corre sola: la incremental cada 5 minutos y la completa cada noche a las 02:30, si el programador de tareas de Laravel está activo (cron con php artisan schedule:run).')
                ->columns(['default' => 2, 'lg' => 5])
                ->components([
                    TextEntry::make('ultima_fecha')->label('Cuándo')
                        ->state(fn () => ($u = $this->ultima()) ? Carbon::parse($u['Fecha'])->translatedFormat('D d/m/Y H:i') : null)
                        ->placeholder('Nunca'),
                    TextEntry::make('ultima_modo')->label('Tipo')->state(fn () => $this->ultima()['Modo'] ?? null)->placeholder('—'),
                    TextEntry::make('ultima_origen')->label('Quién')
                        ->state(fn () => ($o = $this->ultima()['Origen'] ?? null) === 'Comando' ? 'Tarea programada' : $o)
                        ->placeholder('—'),
                    TextEntry::make('ultima_duracion')->label('Duración')
                        ->state(fn () => isset($this->ultima()['Duracion']) ? number_format($this->ultima()['Duracion'], 1).' s' : null)
                        ->placeholder('—'),
                    TextEntry::make('ultima_resultado')->label('Resultado')
                        ->state(fn () => $this->ultima()['Resultado'] ?? null)
                        ->badge()
                        ->color(fn (?string $state) => $state === 'Correcta' ? 'success' : 'danger')
                        ->placeholder('—'),
                    TextEntry::make('ultima_detalle')->hiddenLabel()
                        ->state(fn () => $this->ultima()['Detalle'] ?? null)
                        ->columnSpanFull()
                        ->visible(fn () => filled($this->ultima()['Detalle'] ?? null)),
                ]),
            // Lo que sale de Neo4j llega después de abrir la página.
            $this->esqueleto(tarjetas: 4, filas: 4)->visible(fn () => ! $this->cargado),
            Section::make('Marcas de agua por paso')
                ->description('La sincronización incremental lee de MySQL solo las filas que cambiaron después de la marca de cada paso (menos 10 minutos de margen). Los catálogos y el calendario se envían completos cada vez.')
                ->visible(fn () => $this->cargado && $this->errorConexion() === null)
                ->components([
                    RepeatableEntry::make('marcas')
                        ->hiddenLabel()
                        ->state(fn () => $this->marcas ??= $servicio->marcas())
                        ->placeholder('Aún no hay marcas: ejecute una sincronización completa.')
                        ->table([
                            TableColumn::make('Paso'),
                            TableColumn::make('Datos hasta'),
                            TableColumn::make('Última ejecución'),
                            TableColumn::make('Filas leídas'),
                        ])
                        ->schema([
                            TextEntry::make('Paso'),
                            TextEntry::make('Marca')->dateTime('d/m/Y H:i:s')->placeholder('Sin datos'),
                            TextEntry::make('Ejecucion')->dateTime('d/m/Y H:i:s')->placeholder('—'),
                            TextEntry::make('Filas'),
                        ]),
                ]),
            Section::make('Contenido de Neo4j')
                ->visible(fn () => $this->cargado && $this->errorConexion() === null)
                ->columns(['default' => 2, 'md' => 4, 'lg' => 6])
                ->components(array_map(
                    fn (string $clave, string $etiqueta) => TextEntry::make("neo4j_{$clave}")->label($etiqueta)
                        ->state(fn () => number_format(($this->conteos ??= $servicio->conteos())[$clave] ?? 0)),
                    ['estudiantes', 'secciones', 'inscripciones', 'asistencias', 'punteos', 'incidencias', 'anios', 'bimestres', 'jornadas', 'diasAcademicos'],
                    ['Estudiantes', 'Secciones', 'Inscripciones', 'Asistencias', 'Punteos', 'Incidencias', 'Años', 'Bimestres', 'Jornadas', 'Días lectivos'],
                )),
        ]);
    }

    /** @return array<string, mixed>|null */
    protected function ultima(): ?array
    {
        return ($this->ultima ??= [app(SincronizacionNeo4jService::class)->ultima()])[0];
    }

    protected function errorConexion(): ?string
    {
        if ($this->errorConexion === false) {
            $this->errorConexion = app(SincronizacionNeo4jService::class)->errorConexion();
        }

        return $this->errorConexion;
    }
}
