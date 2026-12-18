<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Enums\TipoBitacora;
use App\Exceptions\ProcedimientoException;
use App\Models\Estudiante;
use App\Models\User;
use App\Services\CodigoQrService;
use App\Services\MatriculaService;
use App\Services\ProcedimientosService;
use App\Support\Alcance;
use App\Support\Bitacora;
use App\Support\Suspensiones;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Asistencia > Escanear QR: la pantalla del kiosco. Cada lectura (lector
 * USB, que escribe el código y Enter, o la cámara) llama
 * sp_registrar_asistencia con método QR y la hora de la base; la base
 * decide Presente o Tarde. El resultado se muestra en grande con sonido.
 * Es la única página que abre la cuenta Lector QR.
 */
class EscanearQr extends Page
{
    /** Lecturas que se muestran debajo del resultado. */
    public const RECIENTES = 8;

    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';

    protected static ?string $navigationLabel = 'Escanear QR';

    protected static ?string $title = 'Escanear QR';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-qr-code';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'escanear-qr';

    protected string $view = 'filament.pages.escanear-qr';

    /**
     * Última lectura. Tipo: exito (Presente), tarde, aviso (ya tenía
     * registro hoy) o error.
     *
     * @var array{tipo: string, titulo: string, nombre: ?string, codigo: string, seccion: ?string, detalle: ?string, hora: string}|null
     */
    public ?array $resultado = null;

    /** @var list<array{tipo: string, titulo: string, nombre: ?string, codigo: string, seccion: ?string, detalle: ?string, hora: string}> */
    public array $recientes = [];

    public static function canAccess(): bool
    {
        $usuario = User::actual();

        return Alcance::esLectorQr($usuario) || Alcance::puede($usuario, Permiso::Asistencia);
    }

    public function getSubheading(): ?string
    {
        return ucfirst(now()->translatedFormat('l j \d\e F'));
    }

    /** Registra la asistencia del código leído. */
    public function registrar(string $leido): void
    {
        $codigo = trim($leido);

        if ($codigo === '') {
            return;
        }

        $estudiante = app(CodigoQrService::class)->estudiante($codigo);

        if (! $estudiante) {
            $this->mostrar('error', 'Código no encontrado', null, $codigo, null, 'Ningún estudiante tiene este código.');
            Bitacora::registrar(TipoBitacora::QrNoReconocido, 'Se leyó un código que no es de ningún estudiante: '.mb_strimwidth($codigo, 0, 60, '…'), [
                'Código leído' => mb_strimwidth($codigo, 0, 200, '…'),
                'Pantalla' => 'Escanear QR',
            ]);

            return;
        }

        $nombre = "{$estudiante->Nombre} {$estudiante->Apellido}";
        $seccion = app(MatriculaService::class)->vigente($estudiante)?->Grado_seccion_texto;

        try {
            $fila = app(ProcedimientosService::class)->registrarAsistencia($estudiante->ID_estudiante, null, 'QR')[0] ?? [];
        } catch (ProcedimientoException $e) {
            $previo = $this->registroDeHoy($estudiante);

            // Suspendido hoy: con o sin el registro del cierre, el aviso es el mismo.
            if (($previo?->Nombre_estado ?? null) === Suspensiones::NOMBRE || str_contains($e->getMessage(), 'suspendido')) {
                $this->mostrar('error', 'Estudiante suspendido', $nombre, $estudiante->Codigo_personal, $seccion,
                    $previo ? 'Hoy está suspendido: no se registra asistencia.' : $e->getMessage());

                return;
            }

            // Con permiso justificado hoy: si regresó antes, se levanta el permiso.
            if (($previo?->Nombre_estado ?? null) === Suspensiones::NOMBRE_JUSTIFICADO || str_contains($e->getMessage(), 'permiso justificado')) {
                $this->mostrar('aviso', 'Tiene permiso justificado', $nombre, $estudiante->Codigo_personal, $seccion,
                    ($previo ? 'Hoy tiene permiso justificado.' : $e->getMessage()).' Si ya regresó, levante el permiso en Suspensiones y permisos.');

                return;
            }

            $previo
                ? $this->mostrar('aviso', 'Ya registrado', $nombre, $estudiante->Codigo_personal, $seccion,
                    'Hoy ya tiene '.$previo->Nombre_estado.($previo->Hora ? ' a las '.substr((string) $previo->Hora, 0, 5) : '').'.')
                : $this->mostrar('error', 'No se registró', $nombre, $estudiante->Codigo_personal, $seccion, $e->getMessage());

            return;
        }

        $estado = (string) ($fila['Estado'] ?? '');

        $this->mostrar($estado === 'Presente' ? 'exito' : 'tarde', $estado, $nombre, $estudiante->Codigo_personal, $seccion,
            'Llegó a las '.substr((string) ($fila['Hora'] ?? ''), 0, 5).'.');
    }

    protected function registroDeHoy(Estudiante $estudiante): ?object
    {
        return DB::table('Asistencia as a')
            ->join('Estado_asistencia as ea', 'ea.ID_estado', '=', 'a.ID_estado')
            ->where('a.ID_estudiante', $estudiante->ID_estudiante)
            ->whereRaw('a.Fecha = fn_hoy()')
            ->first(['a.Hora', 'ea.Nombre_estado']);
    }

    protected function mostrar(string $tipo, string $titulo, ?string $nombre, string $codigo, ?string $seccion, ?string $detalle): void
    {
        $this->resultado = [
            'tipo' => $tipo,
            'titulo' => $titulo,
            'nombre' => $nombre,
            'codigo' => $codigo,
            'seccion' => $seccion,
            'detalle' => $detalle,
            'hora' => Carbon::now()->format('H:i:s'),
        ];

        array_unshift($this->recientes, $this->resultado);
        $this->recientes = array_slice($this->recientes, 0, self::RECIENTES);

        $this->dispatch('escaneo', tipo: $tipo);
    }
}
