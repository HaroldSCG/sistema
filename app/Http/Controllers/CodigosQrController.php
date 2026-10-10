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

/**
 * Hojas imprimibles con el código QR (Codigo_personal) de un estudiante o
 * de los inscritos vigentes de una sección. Quien ve la ficha o la sección
 * puede imprimir sus códigos.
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
            'tarjetas' => $qr->estudiantesDeSeccion($seccion->getKey())
                ->map(fn ($e) => $this->tarjeta($qr, $e->Codigo_personal, "{$e->Nombre} {$e->Apellido}", $texto))
                ->all(),
        ]);
    }

    /** @return array{codigo: string, nombre: string, seccion: ?string, svg: string} */
    protected function tarjeta(CodigoQrService $qr, string $codigo, string $nombre, ?string $seccion): array
    {
        return ['codigo' => $codigo, 'nombre' => $nombre, 'seccion' => $seccion, 'svg' => $qr->svg($codigo)];
    }
}
