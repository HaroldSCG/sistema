<?php

namespace App\Filament\Pages;

use App\Enums\TipoBitacora;
use App\Filament\Resources\EstudianteResource;
use App\Models\Estudiante;
use App\Models\User;
use App\Services\CargaEstudiantesService;
use App\Support\Bitacora;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * Personas > Carga de estudiantes: se descarga la plantilla de Excel, se
 * sube llena y los estudiantes aparecen en una tabla editable con su estado
 * de carga. Nada se crea hasta pulsar Crear estudiantes; entonces se crean
 * por lotes y cada fila creada sale de la tabla, así que al final solo
 * quedan las que tuvieron error, con el motivo.
 */
class CargaEstudiantes extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Personas';

    protected static ?string $navigationLabel = 'Carga de estudiantes';

    protected static ?string $title = 'Carga de estudiantes desde Excel';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-up-tray';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'carga-estudiantes';

    /**
     * Filas que se crean en cada petición: la tabla se vacía por partes
     * mientras avanza. Con muchas filas el lote crece para que la carga no
     * pase de unas 25 peticiones.
     */
    private const LOTE = 10;

    private const PETICIONES = 25;

    /** @var array{archivo?: mixed} */
    public ?array $data = ['archivo' => null];

    /**
     * La tabla editable. Es una tabla propia y no un Repeater: con cientos
     * de filas el Repeater tardaba segundos en dibujarse en cada cambio.
     *
     * @var array<string, array{codigo: ?string, nombre: ?string, apellido: ?string, estado: string}>
     */
    public array $filas = [];

    /** @var list<string> filas que faltan por crear en la carga en curso */
    #[Locked]
    public array $cola = [];

    #[Locked]
    public int $creados = 0;

    #[Locked]
    public int $lote = self::LOTE;

    public static function canAccess(): bool
    {
        return User::actual()?->can('create', Estudiante::class) ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(['archivo' => null]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Archivo')
                    ->description('Descargue la plantilla, escriba un estudiante por fila (código personal, nombre y apellido) y súbala. Solo se leen las columnas A, B y C de la primera hoja; lo demás se ignora. Subir otro archivo reemplaza la tabla.')
                    ->headerActions([
                        Action::make('plantilla')
                            ->label('Descargar plantilla')
                            ->icon('heroicon-o-arrow-down-tray')
                            ->color('gray')
                            ->action(fn () => app(CargaEstudiantesService::class)->plantilla()),
                    ])
                    ->components([
                        FileUpload::make('archivo')
                            ->hiddenLabel()
                            ->placeholder('Arrastre aquí el Excel (.xlsx) o haga clic para elegirlo')
                            ->storeFiles(false)
                            ->maxSize(5120)
                            ->live()
                            ->afterStateUpdated(fn ($state) => $this->leerArchivo($state)),
                    ]),
                Section::make('Estudiantes por crear')
                    ->description(fn () => $this->resumen())
                    ->visible(fn () => $this->filas !== [])
                    ->components([
                        View::make('filament.pages.carga-estudiantes-tabla')
                            ->viewData(fn () => [
                                'filas' => $this->filas,
                                'lista' => CargaEstudiantesService::LISTA,
                                'enCarga' => $this->cola !== [],
                            ]),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
            Actions::make([
                Action::make('crear')
                    ->label(fn () => $this->cola !== []
                        ? 'Creando… faltan '.count($this->cola)
                        : 'Crear '.self::cantidad($this->listas(), 'estudiante', 'estudiantes'))
                    ->icon('heroicon-o-user-plus')
                    ->disabled(fn () => $this->listas() === 0 || $this->cola !== [])
                    // Un lote por petición, hasta vaciar la cola: la tabla se actualiza entre lotes.
                    // Si una petición falla, la carga se detiene y lo que no se creó sigue en la tabla.
                    ->alpineClickHandler('$wire.iniciarCarga().then(async (sigue) => { try { while (sigue === true) { sigue = await $wire.crearLote() } } finally { if (sigue !== false) { $wire.detenerCarga() } } })'),
                Action::make('descartar')
                    ->label('Descartar la tabla')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Se quitan todas las filas de la tabla. No se crea ningún estudiante.')
                    ->action(function () {
                        $this->filas = [];
                        $this->cola = [];
                    }),
            ])
                ->key('acciones')
                ->visible(fn () => $this->filas !== []),
        ]);
    }

    protected function leerArchivo(mixed $estado): void
    {
        $archivo = is_array($estado) ? (array_values($estado)[0] ?? null) : $estado;

        if (! $archivo instanceof TemporaryUploadedFile) {
            return;
        }

        try {
            if (mb_strtolower($archivo->getClientOriginalExtension()) !== 'xlsx') {
                throw new RuntimeException('El archivo debe ser un Excel .xlsx, como la plantilla.');
            }

            $filas = app(CargaEstudiantesService::class)->leer($archivo->getRealPath());
        } catch (RuntimeException $e) {
            Notification::make()->title('No se pudo leer el archivo')->body($e->getMessage())->danger()->send();
            Bitacora::registrar(TipoBitacora::CargaExcel, 'No se pudo leer el archivo '.$archivo->getClientOriginalName(), [
                'Archivo' => $archivo->getClientOriginalName(),
                'Error' => $e->getMessage(),
            ]);

            return;
        } finally {
            $this->data['archivo'] = null;
        }

        if ($filas === []) {
            Notification::make()->title('El archivo no tiene estudiantes')->body('Escriba los datos desde la fila 2 de la plantilla, en las columnas A, B y C.')->warning()->send();

            return;
        }

        $this->cola = [];
        $this->filas = [];
        foreach ($filas as $fila) {
            $this->filas[(string) Str::uuid()] = $fila + ['estado' => ''];
        }
        $this->revisar();

        Notification::make()
            ->title(self::cantidad(count($filas), 'estudiante leído', 'estudiantes leídos'))
            ->body('Revise la tabla y corrija lo que haga falta antes de crearlos.')
            ->success()
            ->send();
    }

    /** Una celda editada en la tabla: el estado de todas se recalcula (un código corregido puede dejar de repetirse en otra fila). */
    public function updatedFilas(): void
    {
        $this->revisar();
    }

    public function agregarFila(): void
    {
        if ($this->cola !== []) {
            return;
        }

        $this->filas[(string) Str::uuid()] = ['codigo' => '', 'nombre' => '', 'apellido' => '', 'estado' => ''];
        $this->revisar();
    }

    public function quitarFila(string $clave): void
    {
        if ($this->cola !== []) {
            return;
        }

        unset($this->filas[$clave]);
        $this->revisar();
    }

    /** Vuelve a calcular el estado de carga de todas las filas. */
    public function revisar(): void
    {
        foreach (app(CargaEstudiantesService::class)->revisar($this->filas) as $clave => $estado) {
            $this->filas[$clave]['estado'] = $estado;
        }
    }

    /** Prepara la carga con las filas listas. Devuelve si hay algo que crear. */
    public function iniciarCarga(): bool
    {
        if ($this->cola !== []) {
            return false; // ya hay una carga en curso
        }

        $this->revisar();
        $this->creados = 0;
        $this->cola = array_keys(array_filter(
            $this->filas,
            fn (array $fila) => $fila['estado'] === CargaEstudiantesService::LISTA,
        ));

        $this->lote = max(self::LOTE, (int) ceil(count($this->cola) / self::PETICIONES));

        if ($this->cola === []) {
            Notification::make()->title('No hay filas listas para crear')->body('Corrija las filas marcadas en rojo.')->warning()->send();

            return false;
        }

        return true;
    }

    /** Crea el siguiente lote. Devuelve si quedan filas en la cola. */
    public function crearLote(): bool
    {
        $servicio = app(CargaEstudiantesService::class);

        foreach (array_splice($this->cola, 0, $this->lote) as $clave) {
            $fila = $this->filas[$clave] ?? null;
            if ($fila === null) {
                continue;
            }

            $error = $servicio->crear($fila);
            if ($error === null) {
                unset($this->filas[$clave]);
                $this->creados++;
            } else {
                $this->filas[$clave]['estado'] = $error;
            }
        }

        if ($this->cola !== []) {
            return true;
        }

        $this->terminarCarga();

        return false;
    }

    /** Corta una carga que no terminó: las filas que faltaban se quedan en la tabla. */
    public function detenerCarga(): void
    {
        if ($this->cola === []) {
            return;
        }

        $this->cola = [];
        $this->terminarCarga(detenida: true);
    }

    protected function terminarCarga(bool $detenida = false): void
    {
        $restantes = count($this->filas);

        if ($restantes > 0 || $detenida) {
            $errores = array_map(
                fn (array $fila) => trim(($fila['codigo'] ?? '').' '.($fila['nombre'] ?? '').' '.($fila['apellido'] ?? '')).': '
                    .(in_array($fila['estado'] ?? '', ['', CargaEstudiantesService::LISTA], true) ? 'no se alcanzó a crear' : $fila['estado']),
                array_slice(array_values($this->filas), 0, 50),
            );

            Bitacora::registrar(TipoBitacora::CargaExcel,
                ($detenida ? 'La carga desde Excel se detuvo' : 'La carga desde Excel terminó con errores').": {$this->creados} creados, {$restantes} sin crear", [
                    'Creados' => (string) $this->creados,
                    'Sin crear' => (string) $restantes,
                    'Motivo' => $detenida ? 'Se perdió la conexión durante la carga' : null,
                    'Filas sin crear' => $errores,
                ]);
        }

        Notification::make()
            ->title(self::cantidad($this->creados, 'estudiante creado', 'estudiantes creados'))
            ->body(match (true) {
                $detenida => 'La carga se detuvo por un error de conexión. Las filas que faltaban siguen en la tabla; pulse Crear para seguir.',
                $restantes === 0 => 'La tabla quedó vacía.',
                default => self::cantidad($restantes, 'fila con error sigue', 'filas con error siguen').' en la tabla; corríjalas y vuelva a crear.',
            })
            ->status($restantes === 0 && ! $detenida ? 'success' : 'warning')
            ->actions(array_filter([
                InscripcionMasiva::canAccess() && $this->creados > 0
                    ? Action::make('inscribir')->label('Ir a Inscripción masiva')->url(InscripcionMasiva::getUrl())
                    : null,
                Action::make('estudiantes')->label('Ver estudiantes')->url(EstudianteResource::getUrl())->color('gray'),
            ]))
            ->send();
    }

    protected function listas(): int
    {
        return count(array_filter($this->filas, fn (array $fila) => ($fila['estado'] ?? '') === CargaEstudiantesService::LISTA));
    }

    protected function resumen(): string
    {
        $total = count($this->filas);
        $listas = $this->listas();

        return self::cantidad($total, 'fila', 'filas').': '.self::cantidad($listas, 'lista', 'listas').' para crear'
            .($total > $listas ? ' y '.($total - $listas).' con algo que corregir' : '')
            .'. Puede editar cualquier celda o quitar filas; los estudiantes se crean al pulsar Crear.';
    }

    private static function cantidad(int $n, string $singular, string $plural): string
    {
        return $n.' '.($n === 1 ? $singular : $plural);
    }
}
