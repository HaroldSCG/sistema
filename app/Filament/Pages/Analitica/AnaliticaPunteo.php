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
                    'bimestres' => ['Bimestres', 'linea'],
                    'punteos' => ['Punteo', 'linea'],
                    'cambioConSigno' => ['Cambio', 'linea'],
                    'tendencia' => ['Tendencia', 'titulo'],
                ], vacio: 'Ningún estudiante cambió 2 puntos o más entre bimestres.',
                preparar: fn (array $fila) => [
                    'bimestres' => self::bimestres($fila['bimestreAnterior'] ?? null, $fila['bimestre'] ?? null),
                    'punteos' => self::numero($fila['punteoAnterior'] ?? null).' → '.self::numero($fila['punteoActual'] ?? null),
                    'cambioConSigno' => isset($fila['cambio']) ? ((float) $fila['cambio'] > 0 ? '+' : '').self::numero($fila['cambio']) : null,
                ] + $fila),
        ];
    }

    /** "2026-B3" y "2026-B4" → "3 → 4 de 2026"; entre años, "4 de 2025 → 1 de 2026". */
    public static function bimestres(?string $de, ?string $a): ?string
    {
        $partes = fn (?string $periodo) => preg_match('/^(\d{4})-B(\d)$/', (string) $periodo, $m) ? [$m[1], $m[2]] : null;

        [$anioDe, $numDe] = $partes($de) ?? [null, $de];
        [$anioA, $numA] = $partes($a) ?? [null, $a];

        if ($numDe === null || $numA === null) {
            return null;
        }

        return $anioDe === $anioA
            ? "{$numDe} → {$numA}".($anioA ? " de {$anioA}" : '')
            : "{$numDe} de {$anioDe} → {$numA} de {$anioA}";
    }

    private static function numero(mixed $valor): string
    {
        return $valor === null ? '—' : str_replace('-', '−', number_format((float) $valor, 2));
    }
}
