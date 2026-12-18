<?php

namespace App\Http\Controllers;

use App\Enums\Permiso;
use App\Enums\TipoBitacora;
use App\Models\User;
use App\Services\RespaldoService;
use App\Support\Alcance;
use App\Support\Bitacora;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Descarga de un respaldo de Administración > Respaldos. */
class RespaldosController extends Controller
{
    public function descargar(string $archivo, RespaldoService $respaldos): BinaryFileResponse
    {
        abort_unless(Alcance::puede(User::actual(), Permiso::Mantenimiento), 403);

        $ruta = $respaldos->ruta($archivo);
        abort_if($ruta === null, 404);

        Bitacora::registrar(TipoBitacora::Respaldo, "Respaldo descargado: {$archivo}", null, ['archivo' => $archivo]);

        return response()->download($ruta, $archivo, ['Content-Type' => 'application/zip']);
    }
}
