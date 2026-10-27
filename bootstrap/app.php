<?php

use App\Support\Bitacora;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Detrás de un túnel HTTPS (ngrok, Cloudflare Tunnel) o un proxy, para
        // que Laravel arme los enlaces con https:// y el teléfono pueda usar la
        // cámara. Valores: * (cualquiera) o las IP separadas por coma.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Cada error que Laravel reporta queda también en Administración > Bitácora > Sistema.
        $exceptions->report(fn (Throwable $e) => Bitacora::excepcion($e));
    })->create();
