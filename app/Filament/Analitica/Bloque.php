<?php

namespace App\Filament\Analitica;

use Closure;

/**
 * Una consulta de neo4j_metricas.cypher mostrada como tabla en un tablero
 * de analítica: qué columnas enseña, con qué etiqueta y en qué formato.
 *
 * Formatos: texto, num, pct, periodo, fecha, lista, si_no, r (correlación),
 * titulo (MAYÚSCULAS → Primera letra), rango ("1. menos de 70%" → "Menos de 70%"),
 * linea (texto en una sola línea).
 */
final class Bloque
{
    /**
     * @param  array<string, array{0: string, 1?: string}>  $columnas  columna de la consulta => [etiqueta, formato]
     * @param  array<string, mixed>  $parametros  claves de $p propias de esta consulta (umbrales)
     * @param  bool  $resumen  una sola fila mostrada como etiqueta y valor
     * @param  bool  $invertir  mostrar las filas al revés (lo más reciente primero)
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $preparar  agrega columnas calculadas a cada fila
     */
    public function __construct(
        public readonly string $clave,
        public readonly string $titulo,
        public readonly ?string $descripcion,
        public readonly string $consulta,
        public readonly array $columnas,
        public readonly array $parametros = [],
        public readonly bool $resumen = false,
        public readonly ?string $vacio = null,
        public readonly int $limite = 100,
        public readonly bool $invertir = false,
        public readonly ?Closure $preparar = null,
    ) {}
}
