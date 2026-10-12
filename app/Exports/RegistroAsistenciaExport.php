<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Registro de asistencia a Excel con los filtros y el orden que el usuario
 * tiene en pantalla. Usa OpenSpout, que ya viene con Filament: descarga al
 * instante, sin cola de trabajos.
 */
class RegistroAsistenciaExport
{
    private const ENCABEZADOS = [
        'Fecha', 'Hora', 'Código', 'Estudiante', 'Sección', 'Jornada', 'Bimestre', 'Estado',
        'Método', 'Justificada', 'Registró', 'Observación', 'Corrigió', 'Motivo de corrección', 'Fecha de corrección',
    ];

    public function descargar(Builder $consulta): BinaryFileResponse
    {
        $ruta = tempnam(sys_get_temp_dir(), 'registro').'.xlsx';

        $writer = new Writer;
        $writer->openToFile($ruta);
        $writer->addRow(Row::fromValues(self::ENCABEZADOS, (new Style)->setFontBold()));

        foreach ($consulta->cursor() as $fila) {
            $writer->addRow(Row::fromValues([
                Carbon::parse($fila->Fecha)->format('d/m/Y'),
                $fila->Hora ? substr((string) $fila->Hora, 0, 5) : '',
                $fila->Codigo_personal,
                $fila->Nombre_completo,
                $fila->Texto_seccion,
                $fila->Nombre_jornada,
                $fila->Bimestre ?? '',
                $fila->Nombre_estado,
                $fila->Metodo_registro,
                $fila->Justificada ? 'Sí' : 'No',
                $fila->Usuario_registro,
                $fila->Observacion ?? '',
                $fila->Usuario_correccion ?? '',
                $fila->Motivo_correccion ?? '',
                $fila->Fecha_correccion ? Carbon::parse($fila->Fecha_correccion)->format('d/m/Y H:i') : '',
            ]));
        }

        $writer->close();

        return response()
            ->download($ruta, 'registro-asistencia-'.now()->format('Y-m-d-His').'.xlsx')
            ->deleteFileAfterSend();
    }
}
