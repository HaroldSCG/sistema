<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Acceso;
use App\Filament\AvatarIniciales;
use App\Filament\Pages\EscanearQr;
use App\Filament\Pages\PlantillasIncidencia;
use App\Filament\Tema;
use App\Http\Controllers\BitacoraNavegadorController;
use App\Http\Controllers\CodigosQrController;
use App\Http\Controllers\PlantillasController;
use App\Http\Controllers\ReportesController;
use App\Http\Controllers\RespaldosController;
use App\Http\Middleware\LectorSoloEscanea;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Acceso::class)
            ->brandName('Asistencia QR')
            // Tema: public/css/tema/asistencia.css, con fuentes propias en public/fonts/tema.
            ->brandLogo(fn () => view('filament.tema.marca'))
            ->brandLogoHeight('2.25rem')
            ->colors(Tema::COLORES)
            ->font('Nunito', url: Tema::recurso('fonts/tema/fuentes.css'), provider: LocalFontProvider::class, preload: [asset('fonts/tema/nunito-latin-wght-normal.woff2')])
            ->monoFont('IBM Plex Mono', provider: LocalFontProvider::class)
            ->defaultAvatarProvider(AvatarIniciales::class)
            // Sin barra superior: el logo va arriba del menú y el usuario, al pie.
            ->topbar(false)
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => '<link rel="stylesheet" href="'.e(Tema::recurso('css/tema/asistencia.css')).'" />')
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.tema.graficas'))
            ->renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, fn () => view('filament.tema.portada'), scopes: Acceso::class)
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_END, fn () => view('filament.tema.ayuda'), scopes: Acceso::class)
            ->globalSearch(false)
            // Entre páginas del panel solo se cambia el contenido (sin volver a
            // cargar estilos y scripts). Escanear QR (la cámara) y Plantillas
            // de incidencias (el editor del documento) usan su propio script
            // y se abren siempre como página completa.
            ->spa()
            ->spaUrlExceptions(fn (): array => [EscanearQr::getUrl(), PlantillasIncidencia::getUrl().'*', url('admin/qr/*'), url('admin/respaldos/*'), url('admin/reportes/vista*'), url('admin/reportes/excel*')])
            // Indicador de carga mientras se abre la página siguiente.
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => Blade::render("@include('filament.carga.estilos')"))
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => Blade::render("@include('filament.carga.navegacion')"))
            ->renderHook(PanelsRenderHook::BODY_END, fn () => Blade::render("@include('filament.carga.script')"))
            // Los errores de la consola del navegador van a Bitácora > Sistema.
            ->renderHook(PanelsRenderHook::BODY_END, fn () => Blade::render("@include('filament.bitacora.navegador')"))
            ->navigationGroups([
                'Asistencia',
                'Control actitudinal',
                'Analítica',
                'Reportes',
                'Personas',
                'Calendario académico',
                'Estructura académica',
                'Administración',
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                LectorSoloEscanea::class,
            ])
            ->authenticatedRoutes(function () {
                Route::get('qr/estudiante/{estudiante}', [CodigosQrController::class, 'estudiante'])->name('qr.estudiante');
                Route::get('qr/seccion/{seccion}', [CodigosQrController::class, 'seccion'])->name('qr.seccion');
                Route::get('qr/estudiante/{estudiante}/descargar', [CodigosQrController::class, 'estudiantePng'])->name('qr.estudiante.descargar');
                Route::get('qr/seccion/{seccion}/descargar', [CodigosQrController::class, 'seccionZip'])->name('qr.seccion.descargar');
                Route::get('plantillas/disenos/{archivo}', [PlantillasController::class, 'diseno'])->where('archivo', '[^/]+')->name('plantillas.diseno');
                Route::get('plantillas/markdown/{tipo}/{archivo}', [PlantillasController::class, 'markdown'])->whereIn('tipo', ['textos', 'motivos'])->where('archivo', '[^/]+')->name('plantillas.markdown');
                Route::post('plantillas/word', [PlantillasController::class, 'word'])->middleware('throttle:30,1')->name('plantillas.word');
                Route::get('respaldos/{archivo}/descargar', [RespaldosController::class, 'descargar'])->where('archivo', '[^/]+')->name('respaldos.descargar');
                Route::get('reportes/vista', [ReportesController::class, 'vista'])->name('reportes.vista');
                Route::get('reportes/excel', [ReportesController::class, 'excel'])->name('reportes.excel');
                Route::post('bitacora/navegador', BitacoraNavegadorController::class)->middleware('throttle:30,1')->name('bitacora.navegador');
            });
    }
}
