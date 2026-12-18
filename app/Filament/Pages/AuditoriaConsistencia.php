<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Filament\Concerns\CargaDiferida;
use App\Filament\Resources\CicloEscolarResource;
use App\Filament\Resources\DiaNoLaborableResource;
use App\Filament\Resources\DocenteGuiaResource;
use App\Filament\Resources\EstudianteResource;
use App\Filament\Resources\JornadaResource;
use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\ProcedimientosService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Schema;

/**
 * Administración > Auditoría de consistencia: sp_auditoria_consistencia
 * con cada control en OK o REVISAR, primero los que hay que revisar, y el
 * enlace a la página donde se corrige con una indicación de cómo. El
 * procedimiento revisa toda la base y tarda unos segundos: la página se
 * abre con un indicador de carga y lo ejecuta después.
 */
class AuditoriaConsistencia extends Page
{
    use CargaDiferida;

    /**
     * Dónde y cómo se corrige cada control, por su número. Sin página: se
     * corrige en una meta pendiente o directamente en la base.
     *
     * @var array<string, array{0: ?string, 1: string}>
     */
    public const CORRECCIONES = [
        '01' => ['estudiantes', 'Dos fichas con el mismo código: corrija el código en una de ellas.'],
        '02' => ['estudiantes', 'Mismo nombre y apellido: revise si son la misma persona. Si son personas distintas no hay nada que corregir.'],
        '03' => ['docentes', 'Dos docentes con el mismo código: corrija el código en Usuarios.'],
        '04' => ['anios', 'Un año sin sus cuatro bimestres: el año se crea con ellos, así que se corrige en la base de datos.'],
        '05' => ['anios', 'Una jornada sin filas de bimestre en algún año: use Reparar filas en ese año.'],
        '06' => ['bimestres', 'Complete las fechas de los cuatro bimestres de la jornada.'],
        '07' => ['bimestres', 'Cada bimestre debe empezar el día siguiente al fin del anterior.'],
        '08' => ['bimestres', 'Ajuste las fechas para que queden dentro del año del bimestre.'],
        '09' => ['jornadas', 'Marque al menos un día hábil en la jornada.'],
        '10' => ['jornadas', 'La hora de fin debe ser posterior a la de inicio.'],
        '11' => ['feriados', 'Anule el feriado o la suspensión repetida.'],
        '12' => ['asignaciones', 'Quite o cambie el docente inactivo en esas secciones.'],
        '13' => ['asignaciones', 'Revise la línea de tiempo de la sección y cancele o acorte una de las asignaciones.'],
        '14' => ['mantenimiento', 'Ejecute el mantenimiento: sincroniza el estado de las asignaciones con sus fechas.'],
        '15' => ['asignaciones', 'Cancele la asignación y vuelva a asignar con fechas del año de la sección.'],
        '16' => ['estudiantes', 'Revise las inscripciones del estudiante en su ficha.'],
        '17' => ['estudiantes', 'Revise las inscripciones del estudiante en su ficha; solo una puede quedar abierta.'],
        '18' => ['estudiantes', 'Revise las inscripciones del estudiante en su ficha.'],
        '19' => ['estudiantes', 'Retire al estudiante (cierra la inscripción) o vuelva a activarlo.'],
        '20' => ['registro', 'Registros en días que la jornada ya no tiene como hábiles: corríjalos o vuelva a activar el día.'],
        '21' => ['registro', 'Se registraron antes de declarar el feriado: corríjalos si no debían contar.'],
        '22' => ['bimestres', 'Ajuste los bimestres de la jornada para que cubran esas fechas.'],
        '23' => ['registro', 'Revise la inscripción del estudiante en esas fechas.'],
        '24' => ['registro', 'El horario de la jornada cambió después del registro: corrija los que no correspondan.'],
        '25' => ['cierres', 'Cierre esos días desde Cierres.'],
        '26' => ['punteos', 'Punteos de bimestres en que el estudiante no estaba inscrito: se corrigen en la base de datos.'],
        '27' => ['punteos', 'El punteo no cuadra con su bitácora: se corrige en la base de datos.'],
        '28' => ['punteos', 'La bitácora tiene saltos: se corrige en la base de datos.'],
        '29' => ['solicitudes', 'Solicitud y bitácora no coinciden: se corrige en la base de datos.'],
        '30' => [null, 'Se resuelve en Justificaciones (meta 6, pendiente).'],
        '31' => [null, 'Registros que apuntan a filas que ya no existen: se corrige en la base de datos.'],
        '32' => [null, 'Se resuelve en Justificaciones (meta 6, pendiente).'],
        '33' => ['suspensiones', 'Días marcados Suspendido o Justificado sin una suspensión de su tipo que los cubra: se corrige en la base de datos.'],
        '34' => ['suspensiones', 'Dos suspensiones vigentes del mismo estudiante se cruzan: levante o anule una de ellas.'],
        '35' => ['suspensiones', 'Ausencias del sistema en días de suspensión: se corrige en la base de datos.'],
    ];

    protected static string|\UnitEnum|null $navigationGroup = 'Administración';

    protected static ?string $navigationLabel = 'Auditoría de consistencia';

    protected static ?string $title = 'Auditoría de consistencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'auditoria';

    /** @var list<array<string, mixed>>|null */
    protected ?array $controles = null;

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Mantenimiento);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('revisar')
                ->label('Volver a revisar')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(fn () => $this->controles = null),
        ];
    }

    public function content(Schema $schema): Schema
    {
        if (! $this->cargado) {
            return $schema->components([$this->indicadorCarga('Revisando la consistencia…')]);
        }

        return $schema->components([
            Callout::make(fn () => 'Los '.count($this->controles()).' controles están en OK')
                ->success()
                ->visible(fn () => $this->porRevisar() === 0),
            Callout::make(fn () => $this->porRevisar().' de '.count($this->controles()).' controles para revisar')
                ->description('Cada uno lleva a la página donde se corrige. Después use Volver a revisar.')
                ->warning()
                ->visible(fn () => $this->porRevisar() > 0),
            RepeatableEntry::make('controles')
                ->hiddenLabel()
                ->state(fn () => $this->controles())
                ->table([
                    TableColumn::make('Control'),
                    TableColumn::make('Hallazgos'),
                    TableColumn::make('Resultado'),
                    TableColumn::make('Dónde se corrige'),
                    TableColumn::make('Cómo'),
                ])
                ->schema([
                    TextEntry::make('Control'),
                    TextEntry::make('Hallazgos'),
                    TextEntry::make('Resultado')->badge()->color(fn (string $state) => $state === 'OK' ? 'success' : 'warning'),
                    TextEntry::make('Pagina')
                        ->placeholder('—')
                        ->color('primary')
                        ->url(fn (TextEntry $component) => $component->getContainer()->getConstantState()['Url'] ?? null),
                    TextEntry::make('Ayuda')->color('gray'),
                ]),
        ]);
    }

    /**
     * Resultado de sp_auditoria_consistencia con su número, página y ayuda;
     * primero los que están en REVISAR.
     *
     * @return list<array{Numero: string, Control: string, Hallazgos: int, Resultado: string, Pagina: ?string, Url: ?string, Ayuda: string}>
     */
    public function controles(): array
    {
        return $this->controles ??= collect(app(ProcedimientosService::class)->auditoriaConsistencia())
            ->map(function (array $fila) {
                $numero = substr($fila['Control'], 0, 2);
                [$destino, $ayuda] = self::CORRECCIONES[$numero] ?? [null, 'Se corrige en la base de datos.'];
                [$pagina, $url] = self::destino($destino);

                return [
                    'Numero' => $numero,
                    'Control' => $fila['Control'],
                    'Hallazgos' => (int) $fila['Hallazgos'],
                    'Resultado' => $fila['Resultado'],
                    'Pagina' => $pagina,
                    'Url' => $url,
                    'Ayuda' => $ayuda,
                ];
            })
            ->sortBy([fn ($a, $b) => ($a['Resultado'] === 'OK') <=> ($b['Resultado'] === 'OK'), 'Numero'])
            ->values()
            ->all();
    }

    protected function porRevisar(): int
    {
        return collect($this->controles())->where('Resultado', '<>', 'OK')->count();
    }

    /**
     * Nombre y URL de la página donde se corrige, si el usuario puede abrirla.
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected static function destino(?string $clave): array
    {
        [$nombre, $puede, $url] = match ($clave) {
            'estudiantes' => ['Estudiantes', EstudianteResource::canViewAny(), fn () => EstudianteResource::getUrl()],
            'docentes' => UserResource::canViewAny()
                ? ['Usuarios', true, fn () => UserResource::getUrl()]
                : ['Docentes guía', DocenteGuiaResource::canViewAny(), fn () => DocenteGuiaResource::getUrl()],
            'anios' => ['Años académicos', CicloEscolarResource::canViewAny(), fn () => CicloEscolarResource::getUrl()],
            'bimestres' => ['Bimestres por jornada', BimestresJornada::canAccess(), fn () => BimestresJornada::getUrl()],
            'jornadas' => ['Jornadas', JornadaResource::canViewAny(), fn () => JornadaResource::getUrl()],
            'feriados' => ['Feriados y suspensiones', DiaNoLaborableResource::canViewAny(), fn () => DiaNoLaborableResource::getUrl()],
            'asignaciones' => ['Asignación docente', TableroAsignaciones::canAccess(), fn () => TableroAsignaciones::getUrl()],
            'mantenimiento' => ['Mantenimiento', Mantenimiento::canAccess(), fn () => Mantenimiento::getUrl()],
            'registro' => ['Registro de asistencia', RegistroAsistencia::canAccess(), fn () => RegistroAsistencia::getUrl()],
            'cierres' => ['Cierres', CierresAsistencia::canAccess(), fn () => CierresAsistencia::getUrl()],
            'punteos' => ['Punteos por sección', PunteosActitudinales::canAccess(), fn () => PunteosActitudinales::getUrl()],
            'solicitudes' => ['Bandeja de solicitudes', BandejaSolicitudes::canAccess(), fn () => BandejaSolicitudes::getUrl()],
            'suspensiones' => ['Suspensiones', Suspensiones::canAccess(), fn () => Suspensiones::getUrl(['vista' => 'historial'])],
            default => [null, false, null],
        };

        return [$nombre, $puede ? $url() : null];
    }
}
