<?php

namespace App\Http\Controllers;

use App\Filament\Pages\PlantillasIncidencia;
use App\Services\DocumentoWordService;
use App\Services\PlantillasService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Archivos de Plantillas de incidencias: el .docx de un diseño (el
 * navegador lo dibuja como fondo de la vista previa), la descarga de un
 * markdown de textos o motivos y la exportación del documento terminado
 * a Word.
 */
class PlantillasController extends Controller
{
    public function diseno(string $archivo, PlantillasService $plantillas): BinaryFileResponse
    {
        abort_unless(PlantillasIncidencia::canAccess(), 403);

        $ruta = $plantillas->rutaDiseno($archivo) ?? abort(404);

        return response()->file($ruta, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    public function markdown(string $tipo, string $archivo, PlantillasService $plantillas): BinaryFileResponse
    {
        abort_unless(PlantillasIncidencia::canAccess(), 403);

        $ruta = $plantillas->rutaMarkdown($tipo, $archivo) ?? abort(404);

        return response()->download($ruta, $archivo, ['Content-Type' => 'text/markdown; charset=UTF-8']);
    }

    public function word(Request $request, PlantillasService $plantillas, DocumentoWordService $word): BinaryFileResponse
    {
        abort_unless(PlantillasIncidencia::canAccess(), 403);

        $datos = $request->validate([
            'html' => ['required', 'string', 'max:2000000'],
            'diseno' => ['nullable', 'string', 'max:255'],
            'formato' => ['nullable', 'string', 'max:2000'],
            'nombre' => ['nullable', 'string', 'max:150'],
            'hoja' => ['nullable', 'string', 'max:20'],
        ]);

        $formato = json_decode($datos['formato'] ?? '{}', true);

        try {
            $hoja = PlantillasService::HOJAS[$datos['hoja'] ?? 'diseno'] ?? null;
            $ruta = $word->generar($datos['html'], is_array($formato) ? $formato : [], $plantillas->rutaDiseno($datos['diseno'] ?? null),
                $hoja && $hoja['ancho'] ? ['ancho' => $hoja['ancho'], 'alto' => $hoja['alto']] : null);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        $nombre = trim(preg_replace('/[^\pL\pN ._()-]+/u', '', $datos['nombre'] ?? '') ?? '') ?: 'Reporte de incidencia';

        return response()->download($ruta, Str::limit($nombre, 120, '').'.docx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend();
    }
}
