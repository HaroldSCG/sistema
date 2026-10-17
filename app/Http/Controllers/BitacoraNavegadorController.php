<?php

namespace App\Http\Controllers;

use App\Enums\TipoBitacora;
use App\Models\User;
use App\Support\Bitacora;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Recibe los errores que el navegador muestra en la consola (y las fallas
 * de la cámara del lector QR) y los deja en Bitácora > Sistema. Lo llama
 * el script de resources/views/filament/bitacora/navegador.blade.php.
 */
class BitacoraNavegadorController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $datos = $request->validate([
            'tipo' => ['required', 'in:error,camara'],
            'mensaje' => ['required', 'string', 'max:1000'],
            'origen' => ['nullable', 'string', 'max:500'],
            'pila' => ['nullable', 'string', 'max:4000'],
            'pagina' => ['nullable', 'string', 'max:500'],
        ]);

        $camara = $datos['tipo'] === 'camara';

        // Un error que se repite en cada clic se anota una vez cada 10 minutos por usuario.
        if (Bitacora::primeraVez('navegador|'.User::actual()?->id.'|'.$datos['tipo'].'|'.$datos['mensaje'])) {
            Bitacora::registrar(
                $camara ? TipoBitacora::CamaraQr : TipoBitacora::ErrorNavegador,
                ($camara ? 'Cámara del lector QR: ' : 'Error en el navegador: ').Str::limit($datos['mensaje'], 180),
                [
                    'Mensaje' => $datos['mensaje'],
                    'Página' => $datos['pagina'] ?? null,
                    'Origen' => $datos['origen'] ?? null,
                    'Navegador' => Str::limit((string) $request->userAgent(), 300),
                    'Detalle de la consola' => $datos['pila'] ?? null,
                ],
            );
        }

        return response()->noContent();
    }
}
