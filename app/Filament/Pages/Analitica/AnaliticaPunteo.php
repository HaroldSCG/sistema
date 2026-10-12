<?php

namespace App\Filament\Pages\Analitica;

use App\Filament\Analitica\Bloque;
use App\Filament\Analitica\TableroAnalitica;

/** Analítica > Punteo actitudinal: promedio por grupo y cambios fuertes entre bimestres. */
class AnaliticaPunteo extends TableroAnalitica
{
    protected static ?string $navigationLabel = 'Punteo actitudinal';

    protected static ?string $title = 'Analítica del punteo actitudinal';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'analitica/punteo';

    protected function bloques(): array
    {
        return [
            new Bloque('punteo', 'Punteo por grupo', 'Promedio del punteo actual y su cambio frente al bimestre anterior.',
                'punteo_actitudinal', [
                    'grupoNombre' => ['Grupo'],
                    'estudiantes' => ['Estudiantes'],
                    'punteoActual' => ['Punteo', 'num'],
                    'punteoAnterior' => ['Bimestre anterior', 'num'],
                    'variacionAbsoluta' => ['Cambio', 'num'],
                    'variacionPorcentual' => ['Cambio %', 'pct'],
                    'punteoMinimo' => ['Mínimo', 'num'],
                    'punteoMaximo' => ['Máximo', 'num'],
                ]),
            new Bloque('cambios', 'Cambios de 2 puntos o más', 'Estudiantes cuyo punteo subió o bajó al menos 2 puntos entre dos bimestres seguidos.',
                'patron_cambio_punteo', [
                    'estudiante' => ['Estudiante'],
                    'codigoPersonal' => ['Código'],
                    'secciones' => ['Sección', 'lista'],
                    'bimestreAnterior' => ['De', 'periodo'],
                    'bimestre' => ['A', 'periodo'],
                    'punteoAnterior' => ['Antes', 'num'],
                    'punteoActual' => ['Después', 'num'],
                    'cambio' => ['Cambio', 'num'],
                    'tendencia' => ['Tendencia', 'titulo'],
                ], vacio: 'Ningún estudiante cambió 2 puntos o más entre bimestres.'),
        ];
    }
}
