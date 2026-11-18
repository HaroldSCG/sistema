<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcedimientoException;
use App\Filament\Acciones\AccionesAsistencia;
use App\Models\GradoSeccion;
use App\Models\User;
use App\Services\CalendarioService;
use App\Services\ListaAsistenciaService;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Support\Alcance;
use App\Support\TiempoReal;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * Asistencia > Pasar lista: la asistencia de una sección como una hoja de
 * cálculo, con los estudiantes en filas y los días lectivos del año (o de
 * un bimestre) en columnas. Cada celda muestra el estado con color e ícono.
 *
 * - Superadmin, Administrador y Secretaría editan: en un día de hoy o
 *   pasado sin registro, "Marcar llegada" (sp_registrar_asistencia, método
 *   Manual); con registro, "Corregir" (sp_corregir_asistencia). La base
 *   decide Presente o Tarde. Los días de una suspensión no se editan aquí.
 * - Dirección ve todas las secciones; un docente guía, solo las suyas. Los
 *   dos sin editar.
 * - Los días futuros salen en gris y no se editan.
 * - Se actualiza con el aviso por WebSocket (Reverb) de cada escritura; sin
 *   Reverb, cada minuto.
 */
class PasarLista extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';

    protected static ?string $navigationLabel = 'Pasar lista';

    protected static ?string $title = 'Pasar lista';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'pasar-lista';

    protected string $view = 'filament.pages.pasar-lista';

    protected \Filament\Support\Enums\Width|string|null $maxContentWidth = 'full';

    #[Url]
    public ?int $anio = null;

    #[Url]
    public ?int $seccion = null;

    /** 0 = todo el año. */
    #[Url]
    public int $bimestre = 0;

    /** Columnas de totales desplegadas. */
    public bool $verTotales = false;

    public static function canAccess(): bool
    {
        $usuario = User::actual();

        return AccionesAsistencia::puedeRegistrar() || Alcance::veTodo($usuario) || Alcance::seccionesDocente($usuario) !== [];
    }

    public function mount(): void
    {
        $this->anio ??= (int) now()->year;
        $this->validarSeccion();

        // Un docente con una sola sección la ve sin elegir.
        if (blank($this->seccion) && count($opciones = $this->secciones()) === 1) {
            $this->seccion = (int) array_key_first($opciones);
        }
    }

    /** @return array<string, string> */
    protected function getListeners(): array
    {
        return [...parent::getListeners(), ...TiempoReal::escuchas('actualizarEnVivo')];
    }

    /**
     * Aviso por WebSocket o consulta periódica: con volver a dibujar basta.
     *
     * @param  array<string, mixed>  $evento
     */
    public function actualizarEnVivo(array $evento = []): void {}

    public function updatedAnio(): void
    {
        $this->seccion = null;
    }

    public function updatedSeccion(): void
    {
        $this->validarSeccion();
    }

    public function alternarTotales(): void
    {
        $this->verTotales = ! $this->verTotales;
    }

    public function puedeEditar(): bool
    {
        return AccionesAsistencia::puedeRegistrar();
    }

    /** @return array<int, string> */
    public function anios(): array
    {
        $anios = DB::table('Grado_seccion')->distinct()->orderByDesc('Anio')->pluck('Anio')->map(fn ($a) => (int) $a)->all();

        return array_combine($anios, $anios) ?: [(int) now()->year => (string) now()->year];
    }

    /** Secciones que el usuario puede ver en el año elegido. @return array<int, string> */
    public function secciones(): array
    {
        $opciones = app(SeccionesService::class)->opciones($this->anio);
        $usuario = User::actual();

        if (Alcance::veTodo($usuario) || AccionesAsistencia::puedeRegistrar()) {
            return $opciones;
        }

        return array_intersect_key($opciones, array_flip(Alcance::seccionesDocente($usuario)));
    }

    public function seccionActual(): ?GradoSeccion
    {
        return blank($this->seccion) ? null : GradoSeccion::query()->with('jornada')->find($this->seccion);
    }

    /** @return array<string, mixed> */
    public function matriz(): array
    {
        $seccion = $this->seccionActual();

        return $seccion
            ? app(ListaAsistenciaService::class)->matriz($seccion, $this->bimestre ?: null)
            : ['fechas' => [], 'filas' => [], 'hoy' => now()->toDateString()];
    }

    public function textoVentana(): string
    {
        $jornada = $this->seccionActual()?->jornada;

        if (! $jornada) {
            return '';
        }

        $v = app(CalendarioService::class)->ventana($jornada->Hora_inicio, $jornada->Hora_fin, $jornada->Tolerancia_min, $jornada->Anticipacion_min);

        return "{$jornada->Nombre_jornada}: abre a las {$v['abre']}, Presente hasta las {$v['presente_hasta']}, Tarde hasta las {$v['cierre']}.";
    }

    public function segundosSondeo(): int
    {
        return TiempoReal::activo() ? 300 : 60;
    }

    /** Clic en una celda de hoy o pasada, sin registro. */
    public function marcarAction(): Action
    {
        return Action::make('marcar')
            ->authorize(fn () => $this->puedeEditar())
            ->modalHeading(fn (array $arguments) => 'Llegada de '.$this->nombreEstudiante((int) $arguments['estudiante']))
            ->modalDescription(fn (array $arguments) => $this->fechaLarga($arguments['fecha']).'. '.$this->textoVentana())
            ->modalSubmitActionLabel('Registrar')
            ->fillForm(fn (array $arguments) => ['hora' => $this->horaSugerida($arguments['fecha'])])
            ->schema([
                TimePicker::make('hora')->label('Hora de llegada')->seconds(false)->required(),
                TextInput::make('observacion')->label('Observación')->maxLength(255),
            ])
            ->action(function (array $data, array $arguments, Action $action) {
                $fecha = $this->fechaValida($arguments['fecha']);
                abort_unless($this->inscritoEnSeccion((int) $arguments['estudiante'], $fecha), 422);
                $fila = AccionesAsistencia::llamar($action, fn (ProcedimientosService $sp) => $sp->registrarAsistencia(
                    (int) $arguments['estudiante'], $fecha.' '.substr($data['hora'], 0, 5).':00', 'Manual', $data['observacion'] ?: null,
                ));

                Notification::make()
                    ->title($this->nombreEstudiante((int) $arguments['estudiante']).': '.($fila['Estado'] ?? 'registrado'))
                    ->success()
                    ->send();
            });
    }

    /** Clic en una celda con registro: hora vacía = Ausente. */
    public function corregirAction(): Action
    {
        return Action::make('corregir')
            ->authorize(fn () => $this->puedeEditar())
            ->modalHeading(fn (array $arguments) => 'Corregir: '.$this->nombreEstudiante($this->registro($arguments)?->ID_estudiante))
            ->modalDescription(fn (array $arguments) => $this->fechaLarga((string) $this->registro($arguments)?->Fecha).'. La base decide Presente o Tarde según la hora. '
                .'Si hay una justificación pendiente, no se puede marcar Presente hasta resolverla.')
            ->modalSubmitActionLabel('Guardar corrección')
            ->fillForm(function (array $arguments) {
                $registro = $this->registro($arguments);

                return [
                    'hora' => $registro?->Hora ? substr((string) $registro->Hora, 0, 5) : null,
                    'observacion' => $registro?->Observacion,
                ];
            })
            ->schema([
                TimePicker::make('hora')->label('Hora de llegada')->seconds(false)->helperText('Déjela vacía para marcar Ausente.'),
                Textarea::make('observacion')->label('Observación')->maxLength(255),
                Textarea::make('motivo')->label('Motivo de la corrección')->required()->maxLength(255),
            ])
            ->action(function (array $data, array $arguments, Action $action) {
                $registro = $this->registro($arguments);

                if (! $registro) {
                    $action->halt();
                }

                $fila = AccionesAsistencia::llamar($action, fn (ProcedimientosService $sp) => $sp->corregirAsistencia(
                    (int) $registro->ID_asistencia,
                    filled($data['hora']) ? substr($data['hora'], 0, 5).':00' : null,
                    $data['observacion'] ?: null,
                    $data['motivo'],
                ));

                Notification::make()->title('Asistencia corregida: '.($fila['Estado'] ?? ''))->success()->send();
            });
    }

    /** Clic en el encabezado de un día: marca a todos los que aún no tienen registro. */
    public function marcarDiaAction(): Action
    {
        return Action::make('marcarDia')
            ->authorize(fn () => $this->puedeEditar())
            ->modalHeading(fn (array $arguments) => 'Marcar llegada: '.$this->fechaLarga($arguments['fecha']))
            ->modalDescription('Solo a los que aún no tienen registro ese día, todos con la misma hora. '.$this->textoVentana())
            ->modalSubmitActionLabel('Registrar')
            ->fillForm(fn (array $arguments) => ['hora' => $this->horaSugerida($arguments['fecha'])])
            ->schema([
                TimePicker::make('hora')->label('Hora de llegada')->seconds(false)->required(),
            ])
            ->action(function (array $data, array $arguments) {
                $fecha = $this->fechaValida($arguments['fecha']);
                $pendientes = collect($this->matriz()['filas'])
                    ->filter(fn ($fila) => ($fila['celdas'][$fecha]['clave'] ?? null) === 'sin_registro' && $fila['nota'] === null);

                $sp = app(ProcedimientosService::class);
                $estados = [];
                $errores = [];

                foreach ($pendientes as $fila) {
                    try {
                        $estados[] = ($sp->registrarAsistencia($fila['id'], $fecha.' '.substr($data['hora'], 0, 5).':00', 'Manual')[0] ?? [])['Estado'] ?? '';
                    } catch (ProcedimientoException $e) {
                        $errores[] = "{$fila['nombre']}: {$e->getMessage()}";
                    }
                }

                $resumen = collect($estados)->countBy()->map(fn ($n, $estado) => "{$n} {$estado}")->implode(', ');

                Notification::make()
                    ->title(count($estados).' llegadas registradas'.($resumen ? " ({$resumen})" : ''))
                    ->body($errores === [] ? null : implode("\n", array_slice($errores, 0, 5)))
                    ->status($errores === [] ? 'success' : 'warning')
                    ->persistent($errores !== [])
                    ->send();
            });
    }

    public static function fechaLarga(string $fecha): string
    {
        return ucfirst(Carbon::parse($fecha)->translatedFormat('l j \d\e F'));
    }

    protected function validarSeccion(): void
    {
        if (filled($this->seccion) && ! array_key_exists($this->seccion, $this->secciones())) {
            $this->seccion = null;
        }
    }

    /** Fecha de hoy o pasada, de un día de la sección elegida; si no, detiene la acción. */
    protected function fechaValida(mixed $fecha): string
    {
        $fecha = (string) $fecha;

        abort_unless(filled($this->seccion) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) && $fecha <= now()->toDateString(), 422);

        return $fecha;
    }

    protected function inscritoEnSeccion(int $estudiante, string $fecha): bool
    {
        return DB::table('Historial_estudiante')
            ->where('ID_estudiante', $estudiante)
            ->where('ID_gradoseccion', (int) $this->seccion)
            ->where('Fecha_inicio', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('Fecha_fin')->orWhere('Fecha_fin', '>=', $fecha))
            ->exists();
    }

    /** Registro de la celda, solo si es de un estudiante de la sección elegida. */
    protected function registro(array $arguments): ?object
    {
        return DB::table('Asistencia as a')
            ->join('Historial_estudiante as h', 'h.ID_historial', '=', 'a.ID_historial')
            ->where('a.ID_asistencia', (int) ($arguments['asistencia'] ?? 0))
            ->where('h.ID_gradoseccion', (int) $this->seccion)
            ->first(['a.ID_asistencia', 'a.ID_estudiante', 'a.Fecha', 'a.Hora', 'a.Observacion']);
    }

    protected function nombreEstudiante(mixed $id): string
    {
        $e = DB::table('Estudiante')->where('ID_estudiante', (int) $id)->first(['Nombre', 'Apellido']);

        return $e ? "{$e->Nombre} {$e->Apellido}" : 'Estudiante';
    }

    protected function horaSugerida(mixed $fecha): string
    {
        $seccion = $this->seccionActual();

        return $seccion ? app(ListaAsistenciaService::class)->horaSugerida($seccion, (string) $fecha) : now()->format('H:i');
    }
}
