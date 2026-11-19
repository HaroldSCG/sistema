<?php

namespace Tests\Unit;

use App\Filament\Pages\Analitica\AnaliticaConducta;
use PHPUnit\Framework\TestCase;

/** La columna Bimestres de Analítica > Punteo actitudinal > Cambios de 2 puntos o más. */
class BimestresPunteoTest extends TestCase
{
    public function test_une_los_dos_bimestres_en_un_texto_corto(): void
    {
        $this->assertSame('3 → 4 de 2026', AnaliticaConducta::bimestres('2026-B3', '2026-B4'));
        $this->assertSame('4 de 2025 → 1 de 2026', AnaliticaConducta::bimestres('2025-B4', '2026-B1'));
        $this->assertNull(AnaliticaConducta::bimestres(null, '2026-B1'));
    }
}
