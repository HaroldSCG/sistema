<?php

namespace App\Services;

use App\Models\Estudiante;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\Output\QROutputInterface;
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

    /** Imagen PNG (bytes) del código, en blanco y negro, de unos 350 px de lado. */
    public function png(string $contenido): string
    {
        $opciones = new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => false,
            'eccLevel' => EccLevel::M,
            'addQuietzone' => true,
            'scale' => 12,
        ]);

        return (new QRCode($opciones))->render($contenido);
    }

    /**
     * Nombre de archivo a partir de un texto: las palabras unidas con "_",
     * sin signos ni caracteres que Windows no acepta. Conserva tildes y ñ.
     * "Preprimaria - Prekinder, Sección A (2026)" → "Preprimaria_Prekinder_Sección_A_2026".
     */
    public function nombreArchivo(string $texto): string
    {
        $limpio = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $texto);
        $nombre = implode('_', preg_split('/\s+/u', trim((string) $limpio), -1, PREG_SPLIT_NO_EMPTY));

        return $nombre !== '' ? $nombre : 'codigo_qr';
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
