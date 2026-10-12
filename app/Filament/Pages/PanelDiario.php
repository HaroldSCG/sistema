<?php

namespace App\Filament\Pages;

use App\Models\Jornada;
use App\Models\User;
use App\Services\AsistenciaService;
use App\Support\Alcance;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Dashboard;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Panel diario: primera pantalla de todos. Una tarjeta por jornada con el
 * estado del día y sus conteos, las secciones sin captura y los pendientes
 * con enlace. El docente guía sin otros roles solo ve sus secciones.
 */
class PanelDiario extends Dashboard
{
    protected static ?string $title = 'Panel diario';

    protected static ?string $navigationLabel = 'Panel diario';

    /** @var array<int, array{inscritos: int, presentes: int, tardes: int, ausentes: int, sin_registro: int}>|null */
    protected ?array $conteos = null;

    /** La cuenta Lector QR solo abre la pantalla de escaneo. */
    public static function canAccess(): bool
    {
        return ! Alcance::esLectorQr(User::actual());
    }

    public function getSubheading(): ?string
    {
        return ucfirst(now()->translatedFormat('l j \d\e F \d\e Y'));
    }

    public function content(Schema $schema): Schema
    {
        $usuario = User::actual();

        if (! Alcance::veFichas($usuario)) {
            return $schema->components([
                Callout::make('Su cuenta no tiene datos de asistencia que mostrar')
                    ->description('Pida a un administrador los permisos que necesita.')
                    ->info(),
            ]);
        }

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 2])->schema(fn () => array_map(
                fn (Jornada $jornada) => $this->tarjeta($jornada),
                $this->jornadas(),
            )),
            Section::make('Secciones sin captura')
                ->description('Tienen inscritos y ningún registro hoy, aunque su jornada ya empezó a registrar.')
                ->visible(fn () => $this->sinCaptura() !== [])
                ->components([
                    RepeatableEntry::make('sin_captura')
                        ->hiddenLabel()
                        ->state(fn () => $this->sinCaptura())
                        ->table([
                            TableColumn::make('Sección'),
                            TableColumn::make('Jornada'),
                            TableColumn::make('Inscritos'),
                            TableColumn::make(''),
                        ])
                        ->schema([
                            TextEntry::make('Seccion'),
                            TextEntry::make('Nombre_jornada'),
                            TextEntry::make('Inscritos'),
                            TextEntry::make('ID_gradoseccion')
                                ->formatStateUsing(fn () => 'Pasar lista')
                                ->url(fn ($state) => PasarLista::getUrl(['seccion' => $state]))
                                ->color('primary')
                                ->visible(fn () => PasarLista::canAccess()),
                        ]),
                ]),
            Section::make('Pendientes')
                ->columns(['default' => 1, 'md' => 3])
                ->visible(fn () => Alcance::veTodo($usuario))
                ->components([
                    TextEntry::make('justificaciones')
                        ->label('Justificaciones por resolver')
                        ->state(fn () => DB::table('Justificacion_inasistencia')->where('Estado_justificacion', 1)->count())
                        ->size('lg'),
                    TextEntry::make('actitudinal')
                        ->label('Solicitudes actitudinales por resolver')
                        ->state(fn () => DB::table('Solicitud_actitudinal')->where('Estado_solicitud', 1)->count())
                        ->size('lg')
                        ->color(fn (int $state) => $state > 0 ? 'warning' : null)
                        ->url(fn () => BandejaSolicitudes::canAccess() ? BandejaSolicitudes::getUrl() : null),
                    TextEntry::make('sin_cierre')
                        ->label('Días lectivos pasados sin cierre')
                        ->state(fn () => count(app(AsistenciaService::class)->diasSinCierre()))
                        ->size('lg')
                        ->color(fn (int $state) => $state > 0 ? 'danger' : null)
                        ->url(fn () => CierresAsistencia::canAccess() ? CierresAsistencia::getUrl() : null),
                ]),
        ]);
    }

    protected function tarjeta(Jornada $jornada): Component
    {
        $estado = app(AsistenciaService::class)->estadoDia($jornada, now()->toDateString());
        $conteo = $this->conteos()[$jornada->ID_jornada] ?? ['inscritos' => 0, 'presentes' => 0, 'tardes' => 0, 'ausentes' => 0, 'sin_registro' => 0];

        $entrada = fn (string $clave, string $etiqueta, ?string $color = null) => TextEntry::make("j{$jornada->ID_jornada}_{$clave}")
            ->label($etiqueta)
            ->state($conteo[$clave])
            ->size('lg')
            ->color($color);

        return Section::make($jornada->Nombre_jornada)
            ->description($estado['texto'].($estado['motivo'] ? ": {$estado['motivo']}" : ''))
            ->icon(match ($estado['clave']) {
                'no_lectivo' => 'heroicon-o-no-symbol',
                'cerrado' => 'heroicon-o-lock-closed',
                'en_registro' => 'heroicon-o-play-circle',
                default => 'heroicon-o-clock',
            })
            ->iconColor(match ($estado['clave']) {
                'en_registro' => 'success',
                'terminada' => 'warning',
                default => 'gray',
            })
            ->columns(['default' => 3, 'sm' => 5])
            ->components([
                $entrada('inscritos', 'Inscritos'),
                $entrada('presentes', 'Presentes', 'success'),
                $entrada('tardes', 'Tardes', 'warning'),
                $entrada('ausentes', 'Ausentes', 'danger'),
                $entrada('sin_registro', 'Sin registro', $conteo['sin_registro'] > 0 && $estado['clave'] !== 'no_lectivo' ? 'gray' : null),
            ]);
    }

    /** @return list<Jornada> Con días hábiles; al docente, solo las de sus secciones. */
    protected function jornadas(): array
    {
        $secciones = $this->alcance();

        return Jornada::query()
            ->whereHas('dias', fn ($q) => $q->where('Activo', 1))
            ->when($secciones !== null, fn ($q) => $q->whereIn('ID_jornada', DB::table('Grado_seccion')->select('ID_jornada')->whereIn('ID_gradoseccion', $secciones ?: [0])))
            ->orderBy('ID_jornada')
            ->get()
            ->all();
    }

    /** @return array<int, array{inscritos: int, presentes: int, tardes: int, ausentes: int, sin_registro: int}> */
    protected function conteos(): array
    {
        return $this->conteos ??= app(AsistenciaService::class)->conteosPorJornada(now()->toDateString(), $this->alcance());
    }

    /** @return list<array<string, mixed>> */
    protected function sinCaptura(): array
    {
        return app(AsistenciaService::class)->seccionesSinCaptura(now()->toDateString(), $this->alcance());
    }

    /** @return list<int>|null null = todas las secciones. */
    protected function alcance(): ?array
    {
        $usuario = User::actual();

        return Alcance::veTodo($usuario) ? null : Alcance::seccionesDocente($usuario);
    }
}
