<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Models\User;
use App\Services\PlantillasService;
use App\Services\SuspensionesService;
use App\Support\Alcance;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\WithFileUploads;
use RuntimeException;

/**
 * Control actitudinal > Plantillas de incidencias: arma el documento de
 * una falta para imprimir. Vista previa de la hoja con el diseño de Word
 * de fondo y el texto predeterminado editable; en la barra lateral se
 * busca al estudiante (llena [Nombre del Estudiante], [Sección del
 * Estudiante], [Jornada]…), se elige un motivo precargado, la categoría
 * de la falta y la reincidencia. "Editar formato" cambia fuente y
 * espaciado y administra los archivos de designs/. Se imprime o exporta a
 * Word o PDF. Al aprobar una falta en la Bandeja de solicitudes se abre
 * aquí con ?solicitud= y los datos ya cargados. Con ?suspension= (desde
 * Suspensiones) también se marca y llena "Incluir información de la
 * suspensión", que agrega el párrafo de la suspensión al documento.
 *
 * El editor vive en el navegador (Alpine); los métodos públicos de esta
 * página solo devuelven datos y guardan o borran archivos.
 */
class PlantillasIncidencia extends Page
{
    use WithFileUploads;

    protected static string|\UnitEnum|null $navigationGroup = 'Control actitudinal';

    protected static ?string $navigationLabel = 'Plantillas de incidencias';

    protected static ?string $title = 'Plantillas de incidencias';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'plantillas-incidencias';

    protected string $view = 'filament.pages.plantillas-incidencia';

    protected Width|string|null $maxContentWidth = Width::Full;

    #[Url]
    public ?int $solicitud = null;

    /** Suspensión registrada en el módulo Suspensiones (llena su apartado). */
    #[Url]
    public ?int $suspension = null;

    /** Archivo que el navegador sube con $wire.upload antes de guardarlo. */
    public $archivo = null;

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Incidencia);
    }

    public function mount(): void
    {
        // La suspensión trae su incidencia, si la tiene: el documento se arma con las dos.
        $datos = $this->suspension ? app(SuspensionesService::class)->datosPlantilla($this->suspension) : null;
        $this->suspension = $datos['id'] ?? null;
        $this->solicitud ??= $datos['id_solicitud'] ?? null;

        if ($datos && $this->solicitud && ($datos['id_solicitud'] ?? null) !== $this->solicitud
            && (int) DB::table('Solicitud_actitudinal')->where('ID_solicitud', $this->solicitud)->value('ID_estudiante') !== $datos['id_estudiante']) {
            $this->solicitud = null;
        }
    }

    /**
     * Todo lo que necesita el editor al abrir.
     *
     * @return array<string, mixed>
     */
    public function datosIniciales(): array
    {
        $plantillas = app(PlantillasService::class);

        return [
            'campos' => PlantillasService::CAMPOS,
            'categorias' => PlantillasService::categorias(),
            'fecha' => $plantillas->fechaLarga(),
            'solicitud' => $this->solicitud ? $plantillas->datosSolicitud($this->solicitud) : null,
            ...$this->datosSuspension(),
            'archivos' => $this->archivos(),
            'urlDiseno' => route('filament.admin.plantillas.diseno', ['archivo' => '__archivo__']),
            'urlWord' => route('filament.admin.plantillas.word'),
            'urlMarkdown' => route('filament.admin.plantillas.markdown', ['tipo' => '__tipo__', 'archivo' => '__archivo__']),
            'csrf' => csrf_token(),
            'firmas' => PlantillasService::FIRMAS,
            'firmasIniciales' => PlantillasService::FIRMAS_INICIALES,
            'hojas' => PlantillasService::HOJAS,
            'preferencias' => ($id = User::actual()?->getKey()) ? $plantillas->preferencias($id) : null,
        ];
    }

    /**
     * La suspensión de ?suspension=, el estudiante (si no vino una
     * solicitud) y las suspensiones del estudiante para elegir.
     *
     * @return array{suspension: ?array, estudianteSuspension: ?array, suspensionesEstudiante: list<array>}
     */
    protected function datosSuspension(): array
    {
        $servicio = app(SuspensionesService::class);
        $suspension = $this->suspension ? $servicio->datosPlantilla($this->suspension) : null;
        $idEstudiante = $suspension['id_estudiante']
            ?? ($this->solicitud ? DB::table('Solicitud_actitudinal')->where('ID_solicitud', $this->solicitud)->value('ID_estudiante') : null);

        return [
            'suspension' => $suspension,
            'estudianteSuspension' => $suspension && ! $this->solicitud ? app(PlantillasService::class)->datosEstudiante($suspension['id_estudiante']) : null,
            'suspensionesEstudiante' => $idEstudiante ? $servicio->listaPlantilla((int) $idEstudiante) : [],
        ];
    }

    /** @return list<array<string, mixed>> suspensiones vigentes del estudiante */
    public function suspensiones(int $idEstudiante): array
    {
        return app(SuspensionesService::class)->listaPlantilla($idEstudiante);
    }

    /** @return array{dias: ?int, regreso: ?string} */
    public function calcularSuspension(int $idEstudiante, string $inicio, string $fin): array
    {
        if (! strtotime($inicio) || ! strtotime($fin)) {
            return ['dias' => null, 'regreso' => null];
        }

        return app(SuspensionesService::class)->calcular($idEstudiante, $inicio, $fin);
    }

    /** @return list<array<string, mixed>> */
    public function buscar(string $texto): array
    {
        return mb_strlen(trim($texto)) < 2 ? [] : app(PlantillasService::class)->buscarEstudiantes($texto);
    }

    /** @return array<string, mixed>|null */
    public function estudiante(int $id): ?array
    {
        return app(PlantillasService::class)->datosEstudiante($id);
    }

    /** @return array{disenos: list<array>, textos: list<array>, motivos: list<array>} */
    public function archivos(): array
    {
        $plantillas = app(PlantillasService::class);

        return [
            'disenos' => $plantillas->disenos(),
            'textos' => $plantillas->textos(),
            'motivos' => $plantillas->motivos(),
        ];
    }

    /**
     * Guarda el archivo recién subido como diseño, texto o motivos.
     *
     * @param  'disenos'|'textos'|'motivos'  $tipo
     * @return array{ok: bool, archivo?: string, archivos?: array}
     */
    public function guardarArchivo(string $tipo): array
    {
        $plantillas = app(PlantillasService::class);

        try {
            if (! $this->archivo) {
                throw new RuntimeException('No llegó ningún archivo. Inténtelo de nuevo.');
            }

            $nombre = match ($tipo) {
                'disenos' => $plantillas->guardarDiseno($this->archivo),
                'textos', 'motivos' => $plantillas->guardarMarkdown($tipo, $this->archivo),
                default => throw new RuntimeException('Tipo de archivo no válido.'),
            };
        } catch (RuntimeException $e) {
            Notification::make()->title('No se cargó el archivo')->body($e->getMessage())->danger()->persistent()->send();

            return ['ok' => false];
        } finally {
            $this->archivo?->delete();
            $this->archivo = null;
        }

        Notification::make()->title('Archivo cargado')->body($nombre)->success()->send();

        return ['ok' => true, 'archivo' => $nombre, 'archivos' => $this->archivos()];
    }

    /**
     * Guarda el formato, el tamaño de hoja y las firmas como preferencias del usuario.
     *
     * @param  array<string, mixed>  $preferencias
     * @return array{ok: bool, preferencias?: array}
     */
    public function guardarPreferencias(array $preferencias): array
    {
        $usuario = User::actual();

        if (! $usuario) {
            return ['ok' => false];
        }

        $guardadas = app(PlantillasService::class)->guardarPreferencias($usuario->getKey(), $preferencias);
        Notification::make()->title('Preferencias guardadas')->body('Se usarán cada vez que abra Plantillas de incidencias.')->success()->send();

        return ['ok' => true, 'preferencias' => $guardadas];
    }

    /**
     * @param  'disenos'|'textos'|'motivos'  $tipo
     * @return array{ok: bool, archivos?: array}
     */
    public function eliminarArchivo(string $tipo, string $archivo): array
    {
        $plantillas = app(PlantillasService::class);

        try {
            match ($tipo) {
                'disenos' => $plantillas->eliminarDiseno($archivo),
                'textos', 'motivos' => $plantillas->eliminarMarkdown($tipo, $archivo),
                default => throw new RuntimeException('Tipo de archivo no válido.'),
            };
        } catch (RuntimeException $e) {
            Notification::make()->title('No se eliminó el archivo')->body($e->getMessage())->danger()->send();

            return ['ok' => false];
        }

        Notification::make()->title('Archivo eliminado')->body($archivo)->success()->send();

        return ['ok' => true, 'archivos' => $this->archivos()];
    }
}
