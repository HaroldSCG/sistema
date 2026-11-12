<?php

namespace Tests\Feature;

use App\Services\CodigoQrService;
use Tests\TestCase;

/** Nombres de los PNG y del .zip de los códigos QR. */
class CodigoQrArchivoTest extends TestCase
{
    public function test_nombre_de_archivo_une_las_palabras_y_conserva_tildes(): void
    {
        $qr = new CodigoQrService;

        $this->assertSame('Juan_Caal_Soto', $qr->nombreArchivo('Juan Caal Soto'));
        $this->assertSame('María_José_Pérez_Ñuñez', $qr->nombreArchivo('  María José  Pérez Ñuñez '));
        $this->assertSame('Preprimaria_Prekinder_Sección_A_2026', $qr->nombreArchivo('Preprimaria - Prekinder, Sección A (2026)'));
        $this->assertSame('4to_Diversificado_Agroforestal_Sección_A_2026', $qr->nombreArchivo('4to Diversificado - Agroforestal, Sección A (2026)'));
        $this->assertSame('codigo_qr', $qr->nombreArchivo('/:*?'));
    }

    public function test_png_es_una_imagen(): void
    {
        $png = (new CodigoQrService)->png('ABC123');

        $this->assertStringStartsWith("\x89PNG", $png);
        $this->assertGreaterThan(300, getimagesizefromstring($png)[0]);
    }
}
