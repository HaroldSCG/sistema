<?php

namespace App\Exports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Reporte de Reportes > Exportar reportes en Excel: una hoja por tabla
 * (Asistencia, Control actitudinal) con el encabezado del colegio, los
 * filtros y las mismas filas, subtotales y total del reporte. Los números
 * y porcentajes quedan como números para poder sumarlos o graficarlos en
 * Excel. Las gráficas no se exportan (solo están en la impresión y el PDF).
 */
class ReporteExcelExport
{
    /**
     * @param  array<string, mixed>  $reporte  salida de ReportesService::generar()
     * @param  array{nombre: string, texto: string}  $encabezado
     */
    public function descargar(array $reporte, array $encabezado, Carbon $generado): BinaryFileResponse
    {
        $ruta = tempnam(sys_get_temp_dir(), 'reporte').'.xlsx';

        $negrita = (new Style)->setFontBold();
        $titulo = (new Style)->setFontBold()->setFontSize(14);
        $gris = (new Style)->setFontColor('555555');
        $cabecera = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('1F5F99');
        $subtotal = (new Style)->setFontBold()->setBackgroundColor('EEF2F7');
        $total = (new Style)->setFontBold()->setBackgroundColor('DDE6F0');
        $porcentaje = (new Style)->setFormat('0.00" %"');
        $decimal = (new Style)->setFormat('0.00');

        $writer = new Writer;
        $writer->openToFile($ruta);

        foreach ($reporte['tablas'] as $i => $tabla) {
            if ($i > 0) {
                $writer->addNewSheetAndMakeItCurrent();
            }

            $hoja = $writer->getCurrentSheet();
            $hoja->setName(Str::limit($tabla['titulo'], 28, ''));
            foreach ($tabla['columnas'] as $k => [$etiqueta, $clase]) {
                $hoja->setColumnWidth($clase === 'texto' && $etiqueta !== 'Código' ? 36 : 14, $k + 1);
            }

            $writer->addRow(Row::fromValues([$encabezado['nombre']], $titulo));
            foreach (array_filter(explode("\n", (string) $encabezado['texto'])) as $linea) {
                $writer->addRow(Row::fromValues([$linea], $gris));
            }
            $writer->addRow(Row::fromValues([$reporte['titulo'].' · '.$tabla['titulo']], $negrita));
            $writer->addRow(Row::fromValues(['Generado el '.$generado->format('d/m/Y H:i')], $gris));
            foreach ($reporte['filtros'] as [$etiqueta, $valor]) {
                $writer->addRow(Row::fromValues([$etiqueta, $valor]));
            }
            $writer->addRow(Row::fromValues([$tabla['descripcion']], $gris));
            $writer->addRow(Row::fromValues([]));

            if ($tabla['grupos'] === []) {
                $writer->addRow(Row::fromValues(['Sin datos para estos filtros.']));

                continue;
            }

            $encabezados = array_column($tabla['columnas'], 0);
            $fila = function (array $celdas, ?Style $estilo = null) use ($writer, $porcentaje, $decimal) {
                $valores = [];
                $estilos = [];
                foreach ($celdas as $k => $celda) {
                    [$valores[$k], $formato] = self::valor((string) $celda);
                    if ($formato === 'pct') {
                        $estilos[$k] = $porcentaje;
                    } elseif ($formato === 'dec') {
                        $estilos[$k] = $decimal;
                    }
                }
                $writer->addRow(Row::fromValuesWithStyles($valores, $estilo, $estilos));
            };

            $ultimo = count($tabla['grupos']) - 1;
            foreach ($tabla['grupos'] as $g => $grupo) {
                if ($grupo['titulo']) {
                    $writer->addRow(Row::fromValues([$grupo['titulo']], $negrita));
                }
                if ($g === 0 || $grupo['titulo']) {
                    $writer->addRow(Row::fromValues($encabezados, $cabecera));
                }
                foreach ($grupo['filas'] as $celdas) {
                    $fila($celdas);
                }
                if ($grupo['total']) {
                    $fila($grupo['total'], $subtotal);
                }
                if ($g === $ultimo && $tabla['total']) {
                    $fila($tabla['total'], $total);
                }
                if ($grupo['titulo']) {
                    $writer->addRow(Row::fromValues([]));
                }
            }
        }

        $writer->close();

        return response()
            ->download($ruta, Str::slug('reporte '.$reporte['titulo']).'-'.$generado->format('Y-m-d').'.xlsx')
            ->deleteFileAfterSend();
    }

    /**
     * La celda como número cuando lo es ("68.65 %" → 68.65, "9.50" → 9.5,
     * "315" → 315); el texto (códigos, nombres, "—") queda igual.
     *
     * @return array{0: string|int|float, 1: ?string}
     */
    public static function valor(string $celda): array
    {
        if (preg_match('/^-?\d+(\.\d+)?\s?%$/u', $celda)) {
            return [(float) rtrim($celda, " %\u{A0}"), 'pct'];
        }
        if (preg_match('/^-?\d+\.\d+$/', $celda)) {
            return [(float) $celda, 'dec'];
        }
        // Enteros cortos; los códigos con ceros a la izquierda o muy largos siguen como texto.
        if (preg_match('/^(0|-?[1-9]\d{0,8})$/', $celda)) {
            return [(int) $celda, null];
        }

        return [$celda, null];
    }
}
