<?php

namespace App\Http\Middleware;

use App\Filament\Pages\EscanearQr;
use App\Support\Alcance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La cuenta Lector QR solo abre la pantalla de escaneo: cualquier otra
 * página del panel la manda ahí. Corre en las páginas, no en las
 * peticiones de Livewire, que solo salen de una página ya abierta.
 */
class LectorSoloEscanea
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Alcance::esLectorQr($request->user())
            && ! $request->routeIs(EscanearQr::getRouteName(), 'filament.admin.auth.logout')) {
            return redirect(EscanearQr::getUrl());
        }

        return $next($request);
    }
}
