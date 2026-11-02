<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Reportes;
use App\Services\ReportesService;
use App\Support\EncabezadoReporte;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Reporte listo para imprimir o descargar en PDF (Reportes > Exportar
 * reportes). Las hojas se arman en el navegador: resources/views/reportes/vista.blade.php.
 */
class ReportesController extends Controller
{
    public function vista(Request $request, ReportesService $reportes): View
    {
        abort_unless(Reportes::canAccess(), 403);

        $f = ReportesService::normalizar($request->query());
        $alcance = Reportes::alcance();

        if ($alcance !== null && ! in_array($f['tipo'], ReportesService::TIPOS_DOCENTE, true)) {
            abort(403, 'Los docentes guía solo pueden sacar reportes por estudiante o por sección.');
        }

        if (! $f['asistencia'] && ! $f['actitudinal']) {
            $f['asistencia'] = true;
        }

        @set_time_limit(120);

        return view('reportes.vista', [
            'reporte' => $reportes->generar($f, $alcance),
            'encabezado' => EncabezadoReporte::datos(),
            'logo' => EncabezadoReporte::urlLogo(),
            'generado' => now(),
        ]);
    }
}
