<?php

namespace App\Services;

use App\Models\Estudiante;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Códigos QR de los estudiantes. El contenido es solo Codigo_personal
 * (decisión 6 del plan): sin columnas nuevas y sin firma.
 */
class CodigoQrService
{
    /** SVG listo para insertar en HTML; ocupa el ancho de su contenedor. */
    public function svg(string $contenido): string
    {
        $opciones = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'svgAddXmlHeader' => false,
            'eccLevel' => EccLevel::M,
            'addQuietzone' => true,
            'drawLightModules' => false,
            'connectPaths' => true,
        ]);

        $svg = (new QRCode($opciones))->render($contenido);

        return preg_replace('/^<svg /', '<svg width="100%" height="100%" ', $svg, 1);
    }

    /** Estudiante activo por el contenido leído; ignora espacios y mayúsculas. */
    public function estudiante(string $leido): ?Estudiante
    {
        $codigo = trim($leido);

        return $codigo === '' ? null : Estudiante::query()->where('Codigo_personal', $codigo)->first();
    }

    /**
     * Inscritos vigentes hoy en la sección, para imprimir sus códigos.
     *
     * @return Collection<int, object{ID_estudiante: int, Codigo_personal: string, Nombre: string, Apellido: string}>
     */
    public function estudiantesDeSeccion(int $idSeccion): Collection
    {
        return DB::table('Historial_estudiante as h')
            ->join('Estudiante as e', 'e.ID_estudiante', '=', 'h.ID_estudiante')
            ->where('h.ID_gradoseccion', $idSeccion)
            ->where('e.Estado', 1)
            ->whereRaw('h.Fecha_inicio <= fn_hoy()')
            ->where(fn ($q) => $q->whereNull('h.Fecha_fin')->orWhereRaw('h.Fecha_fin >= fn_hoy()'))
            ->orderBy('e.Apellido')
            ->orderBy('e.Nombre')
            ->get(['e.ID_estudiante', 'e.Codigo_personal', 'e.Nombre', 'e.Apellido']);
    }
}
