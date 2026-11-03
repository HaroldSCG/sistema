<?php

namespace Tests\Unit;

use App\Exports\ReporteExcelExport;
use App\Services\ReportesService;
use App\Services\RespaldoService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Partes de Respaldos y Reportes que no necesitan base de datos. */
class RespaldosReportesTest extends TestCase
{
    public function test_normalizar_filtros_del_reporte(): void
    {
        $f = ReportesService::normalizar([
            'tipo' => 'OTRO', 'anio' => '2026', 'idPeriodo' => '', 'secciones' => ['3', '3', 'x', '0', '5'],
            'contenido' => ['actitudinal', 'graficas'], 'porBimestre' => '1',
        ]);

        $this->assertSame('SECCION', $f['tipo']);
        $this->assertSame(2026, $f['anio']);
        $this->assertNull($f['idPeriodo']);
        $this->assertSame([3, 5], $f['secciones']);
        $this->assertFalse($f['asistencia']);
        $this->assertTrue($f['actitudinal']);
        $this->assertTrue($f['graficas']);
        $this->assertTrue($f['porBimestre']);
    }

    public function test_nombres_cortos_para_graficas(): void
    {
        $this->assertSame('1ro Primaria A · Matutina', ReportesService::corto('1ro Primaria, Sección A (2026) · Matutina'));
    }

    public function test_porcentajes_y_tamanos(): void
    {
        $this->assertSame('50.00 %', ReportesService::pct(1, 2));
        $this->assertSame('—', ReportesService::pct(1, 0));
        $this->assertSame('512 B', RespaldoService::tamanoLegible(512));
        $this->assertSame('1.5 MB', RespaldoService::tamanoLegible(1572864));
    }

    public function test_quita_definer_del_respaldo(): void
    {
        $origen = tempnam(sys_get_temp_dir(), 'sql');
        $destino = tempnam(sys_get_temp_dir(), 'sql');
        file_put_contents($origen, "/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\nCREATE DEFINER=`app`@`%` PROCEDURE sp_x() BEGIN END;;\nINSERT INTO t VALUES ('DEFINER=texto');\n");

        $metodo = new ReflectionMethod(RespaldoService::class, 'quitarDefiner');
        $metodo->invoke(new RespaldoService, $origen, $destino);

        $this->assertSame("/*!50013 SQL SECURITY DEFINER */\nCREATE PROCEDURE sp_x() BEGIN END;;\nINSERT INTO t VALUES ('DEFINER=texto');\n", file_get_contents($destino));
        unlink($origen);
        unlink($destino);
    }

    public function test_celdas_del_excel_como_numeros(): void
    {
        $this->assertSame([68.65, 'pct'], ReporteExcelExport::valor('68.65 %'));
        $this->assertSame([9.5, 'dec'], ReporteExcelExport::valor('9.50'));
        $this->assertSame([315, null], ReporteExcelExport::valor('315'));
        $this->assertSame(['E20260130', null], ReporteExcelExport::valor('E20260130'));
        $this->assertSame(['00123', null], ReporteExcelExport::valor('00123'));
        $this->assertSame(['—', null], ReporteExcelExport::valor('—'));
    }
}
