<?php

namespace App\Http\Controllers;

use App\Exports\ReporteExcelExport;
use App\Filament\Pages\Reportes;
use App\Services\ReportesService;
use App\Support\EncabezadoReporte;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Reporte de Reportes > Exportar reportes: la vista para imprimir o
 * descargar en PDF (las hojas se arman en el navegador,
 * resources/views/reportes/vista.blade.php) y el mismo reporte en Excel.
 */
class ReportesController extends Controller
{
    public function vista(Request $request, ReportesService $reportes): View
    {
        $f = $this->filtros($request);
        @set_time_limit(120);

        return view('reportes.vista', [
            'reporte' => $reportes->generar($f, Reportes::alcance()),
            'encabezado' => EncabezadoReporte::datos(),
            'logo' => EncabezadoReporte::urlLogo(),
            'generado' => now(),
            'urlExcel' => route('filament.admin.reportes.excel', $request->query()),
        ]);
    }

    public function excel(Request $request, ReportesService $reportes, ReporteExcelExport $excel): BinaryFileResponse
    {
        // Las gráficas no van en Excel: no se consulta Neo4j.
        $f = array_merge($this->filtros($request), ['graficas' => false]);
        @set_time_limit(120);

        return $excel->descargar($reportes->generar($f, Reportes::alcance()), EncabezadoReporte::datos(), now());
    }

    /** @return array<string, mixed> */
    protected function filtros(Request $request): array
    {
        abort_unless(Reportes::canAccess(), 403);

        $f = ReportesService::normalizar($request->query());

        if (Reportes::alcance() !== null && ! in_array($f['tipo'], ReportesService::TIPOS_DOCENTE, true)) {
            abort(403, 'Los docentes guía solo pueden sacar reportes por estudiante o por sección.');
        }

        if (! $f['asistencia'] && ! $f['actitudinal']) {
            $f['asistencia'] = true;
        }

        return $f;
    }
}
