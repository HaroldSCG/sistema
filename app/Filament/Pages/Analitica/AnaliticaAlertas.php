<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;
use Filament\Forms\Components\Select;

/** Analítica > Alertas: estudiantes y grupos que requieren atención (ausencias o tardanzas altas, reincidencia y grupos con muchas incidencias). */
class AnaliticaAlertas extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Alertas';

    protected static ?string $title = 'Alertas';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'analitica/alertas';

    protected function filtrosIniciales(): array
    {
        return ['estado' => 'AUSENTE'];
    }

    protected function filtrosExtra(): array
    {
        return [
            Select::make('estado')->label('Alerta de asistencia por')
                ->options(['AUSENTE' => 'Ausencias', 'TARDE' => 'Tardanzas'])
                ->selectablePlaceholder(false)
                ->live(),
        ];
    }

    protected function bloques(): array
    {
        $tipo = ($this->seleccion['estado'] ?? 'AUSENTE') === 'TARDE' ? 'tardanzas' : 'ausencias';

        return [
            new Bloque('asistencia', "Estudiantes con muchas {$tipo}",
                "Al menos 3 {$tipo} y el 10 % o más de sus días. Veces el grupo: cuántas veces el porcentaje de su grupo.",
                'patron_asistencia_alta', [
                    'estudiante' => ['Estudiante'],
                    'codigoPersonal' => ['Código'],
                    'grupoNombre' => ['Grupo'],
                    'registrosEsperados' => ['Días'],
                    'cantidad' => [ucfirst($tipo)],
                    'porcentaje' => ['%', 'pct'],
                    'porcentajeGrupo' => ['% del grupo', 'pct'],
                    'vecesElGrupo' => ['Veces el grupo', 'num'],
                ], vacio: "Ningún estudiante llega al umbral de {$tipo}."),
            new Bloque('reincidencia', 'Reincidencia', 'Estudiantes con 2 o más incidencias que restan en el periodo.',
                'patron_reincidencia', [
                    'estudiante' => ['Estudiante'],
                    'codigoPersonal' => ['Código'],
                    'secciones' => ['Sección', 'lista'],
                    'incidenciasNegativas' => ['Incidencias'],
                    'graves' => ['Graves'],
                    'moderadas' => ['Moderadas'],
                    'menores' => ['Menores'],
                    'puntosRestados' => ['Puntos restados', 'num'],
                    'diasEntrePrimeraYUltima' => ['Días entre la primera y la última'],
                ], vacio: 'Ningún estudiante tiene 2 o más incidencias que restan.'),
            new Bloque('concentracion', 'Grupos con muchas incidencias',
                'Grupos con 1.5 veces o más las incidencias por cada 100 estudiantes de la institución.',
                'patron_concentracion_incidencias', [
                    'grupoNombre' => ['Grupo'],
                    'estudiantesActivos' => ['Estudiantes'],
                    'incidencias' => ['Incidencias'],
                    'estudiantesAfectados' => ['Afectados'],
                    'incidenciasPor100' => ['Por cada 100', 'num'],
                    'incidenciasPor100Institucional' => ['Institución por cada 100', 'num'],
                    'vecesLaInstitucion' => ['Veces la institución', 'num'],
                ], vacio: 'Ningún grupo concentra incidencias por encima de la institución.'),
        ];
    }
}
