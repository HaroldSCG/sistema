<?php

namespace App\Http\Controllers;

use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\User;
use App\Services\CodigoQrService;
use App\Services\MatriculaService;
use App\Support\Alcance;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Hojas imprimibles con el código QR (Codigo_personal) de un estudiante o
 * de los inscritos vigentes de una sección, y su descarga en PNG: uno
 * suelto ("Juan_Caal_Soto.png") o los de una sección en un .zip con el
 * nombre de la sección y el año. Quien ve la ficha o la sección puede
 * imprimir y descargar sus códigos.
 */
class CodigosQrController extends Controller
{
    public function estudiante(Estudiante $estudiante, CodigoQrService $qr, MatriculaService $matricula): View
    {
        Gate::authorize('view', $estudiante);

        $seccion = $matricula->vigente($estudiante)?->Grado_seccion_texto;

        return view('qr.imprimir', [
            'titulo' => "Código QR de {$estudiante->Nombre} {$estudiante->Apellido}",
            'tarjetas' => [$this->tarjeta($qr, $estudiante->Codigo_personal, "{$estudiante->Nombre} {$estudiante->Apellido}", $seccion)],
        ]);
    }

    public function seccion(GradoSeccion $seccion, CodigoQrService $qr): View
    {
        abort_unless(Alcance::veSeccion(User::actual(), $seccion->getKey()), 403);

        $texto = DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$seccion->getKey()])->t;

        return view('qr.imprimir', [
            'titulo' => "Códigos QR de {$texto}",
            'descarga' => route('filament.admin.qr.seccion.descargar', $seccion),
            'tarjetas' => $qr->estudiantesDeSeccion($seccion->getKey())
                ->map(fn ($e) => $this->tarjeta($qr, $e->Codigo_personal, "{$e->Nombre} {$e->Apellido}", $texto))
                ->all(),
        ]);
    }

    /** PNG del código del estudiante, con su nombre completo como nombre de archivo. */
    public function estudiantePng(Estudiante $estudiante, CodigoQrService $qr): Response
    {
        Gate::authorize('view', $estudiante);

        $archivo = $qr->nombreArchivo("{$estudiante->Nombre} {$estudiante->Apellido}").'.png';

        return response($qr->png($estudiante->Codigo_personal), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $archivo, Str::ascii($archivo)),
        ]);
    }

    /** Un .zip con el PNG de cada inscrito vigente de la sección. */
    public function seccionZip(GradoSeccion $seccion, CodigoQrService $qr): BinaryFileResponse
    {
        abort_unless(Alcance::veSeccion(User::actual(), $seccion->getKey()), 403);

        $estudiantes = $qr->estudiantesDeSeccion($seccion->getKey());
        abort_if($estudiantes->isEmpty(), 404, 'La sección no tiene estudiantes activos con inscripción vigente hoy.');

        $texto = DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$seccion->getKey()])->t;
        $ruta = tempnam(sys_get_temp_dir(), 'qr');
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo comprimido.');
        }

        // Dos estudiantes con el mismo nombre: el segundo lleva su código.
        $usados = [];
        foreach ($estudiantes as $e) {
            $nombre = $qr->nombreArchivo("{$e->Nombre} {$e->Apellido}");
            if (isset($usados[mb_strtolower($nombre)])) {
                $nombre .= '_'.$qr->nombreArchivo($e->Codigo_personal);
            }
            $usados[mb_strtolower($nombre)] = true;
            $zip->addFromString("{$nombre}.png", $qr->png($e->Codigo_personal));
        }
        $zip->close();

        return response()->download($ruta, $qr->nombreArchivo((string) $texto).'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }

    /** @return array{codigo: string, nombre: string, seccion: ?string, svg: string} */
    protected function tarjeta(CodigoQrService $qr, string $codigo, string $nombre, ?string $seccion): array
    {
        return ['codigo' => $codigo, 'nombre' => $nombre, 'seccion' => $seccion, 'svg' => $qr->svg($codigo)];
    }
}
