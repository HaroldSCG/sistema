<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\PlantillasService;
use App\Support\Alcance;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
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
 * aquí con ?solicitud= y los datos ya cargados.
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

    /** Archivo que el navegador sube con $wire.upload antes de guardarlo. */
    public $archivo = null;

    public static function canAccess(): bool
    {
        return Alcance::tieneRol(User::actual(), Alcance::ROLES_INCIDENCIA);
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
