<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Encabezado de los reportes: nombre del colegio, texto debajo (dirección,
 * teléfono...) y logo. El texto se guarda en storage/app/reportes/encabezado.json
 * y el logo en public/img/reportes (disco "reportes"); los dos entran en los
 * respaldos. Mientras no se guarde nada, se usa el texto precargado.
 */
final class EncabezadoReporte
{
    public const ARCHIVO = 'app/reportes/encabezado.json';

    public const DISCO = 'reportes';

    public const PREDETERMINADO = [
        'nombre' => 'Nombre del colegio',
        'texto' => "Dirección del colegio\nTeléfono · Correo electrónico",
        'logo' => null,
    ];

    /** @return array{nombre: string, texto: string, logo: ?string} */
    public static function datos(): array
    {
        $ruta = storage_path(self::ARCHIVO);
        $guardado = is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
        $datos = array_merge(self::PREDETERMINADO, is_array($guardado) ? array_intersect_key($guardado, self::PREDETERMINADO) : []);

        if ($datos['logo'] !== null && ! Storage::disk(self::DISCO)->exists($datos['logo'])) {
            $datos['logo'] = null;
        }

        return $datos;
    }

    /**
     * Guarda el encabezado. Si cambió el logo, borra el anterior.
     *
     * @param  string|null  $logo  nombre del archivo en public/img/reportes, o null para quitarlo
     */
    public static function guardar(string $nombre, string $texto, ?string $logo): void
    {
        $anterior = self::datos()['logo'];
        $ruta = storage_path(self::ARCHIVO);

        if (! is_dir(dirname($ruta))) {
            mkdir(dirname($ruta), 0755, true);
        }

        file_put_contents($ruta, json_encode([
            'nombre' => trim($nombre),
            'texto' => trim(str_replace("\r\n", "\n", $texto)),
            'logo' => $logo,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($anterior !== null && $anterior !== $logo) {
            Storage::disk(self::DISCO)->delete($anterior);
        }
    }

    /** URL del logo con su fecha de cambio, para que el navegador no use una copia vieja. */
    public static function urlLogo(): ?string
    {
        $logo = self::datos()['logo'];

        return $logo === null ? null : asset('img/reportes/'.rawurlencode($logo)).'?v='.filemtime(public_path('img/reportes/'.$logo));
    }
}
