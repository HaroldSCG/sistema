<?php

declare(strict_types=1);

namespace App\Neo4j;

use Closure;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Copia asistencia_qr (MySQL) hacia Neo4j.
 *
 * MySQL es la fuente de verdad; Neo4j es una réplica analítica que se puede
 * reconstruir completa en cualquier momento.
 *
 * - Lee las vistas v_neo4j_* (mysql_exportacion_neo4j.sql).
 * - Ejecuta las sentencias de neo4j_sincronizacion.cypher, cada lote en su
 *   propia transacción de Neo4j. Si alguna fila no encuentra sus
 *   dependencias (aplicadas < recibidas) el lote se revierte y la
 *   sincronización se detiene sin avanzar la marca de ese paso.
 * - Incremental: cada paso guarda en Neo4j su marca de agua (la mayor
 *   fechaCambio cargada) y en la siguiente ejecución lee solo lo posterior,
 *   menos un margen de solape. Las sentencias son idempotentes, así que
 *   releer filas no duplica nada.
 * - Completa (--completo): recarga todo, recalcula el calendario de todos los
 *   años y elimina de Neo4j lo que ya no existe en MySQL.
 * - Un candado GET_LOCK de MySQL impide dos sincronizaciones simultáneas.
 */
final class SincronizadorNeo4j
{
    /** Paso => [vista, modo, columna clave]. El orden respeta las dependencias. */
    private const PASOS = [
        'anios' => ['v_neo4j_anio', 'catalogo', 'anio'],
        'bimestres' => ['v_neo4j_bimestre', 'catalogo', 'idPeriodo'],
        'jornadas' => ['v_neo4j_jornada', 'catalogo', 'idJornada'],
        'niveles' => ['v_neo4j_nivel', 'catalogo', 'idNivel'],
        'carreras' => ['v_neo4j_carrera', 'catalogo', 'idCarrera'],
        'categorias' => ['v_neo4j_categoria', 'catalogo', 'idCategoria'],
        'calendario' => ['v_neo4j_calendario', 'calendario', 'clave'],
        'secciones' => ['v_neo4j_seccion', 'incremental', 'idGradoSeccion'],
        'estudiantes' => ['v_neo4j_estudiante', 'incremental', 'idEstudiante'],
        'inscripciones' => ['v_neo4j_inscripcion', 'incremental', 'idHistorial'],
        'asistencias' => ['v_neo4j_asistencia', 'incremental', 'idAsistencia'],
        'justificaciones' => ['v_neo4j_justificacion', 'incremental', 'idAsistencia'],
        'actitudinal' => ['v_neo4j_actitudinal', 'incremental', 'idActitudinal'],
        'incidencias' => ['v_neo4j_incidencia', 'incremental', 'idSolicitud'],
        'suspensiones' => ['v_neo4j_suspension', 'incremental', 'idSuspension'],
    ];

    /** Sentencia de reconciliación => [vista, columna clave] (solo en modo completo). */
    private const RECONCILIAR = [
        'reconciliar_secciones' => ['v_neo4j_seccion', 'idGradoSeccion'],
        'reconciliar_estudiantes' => ['v_neo4j_estudiante', 'idEstudiante'],
        'reconciliar_categorias' => ['v_neo4j_categoria', 'idCategoria'],
        'reconciliar_carreras' => ['v_neo4j_carrera', 'idCarrera'],
        'reconciliar_niveles' => ['v_neo4j_nivel', 'idNivel'],
        'reconciliar_jornadas' => ['v_neo4j_jornada', 'idJornada'],
    ];

    private const CANDADO = 'asistencia_qr_neo4j';

    /** @var array<string, string> */
    private array $sentencias;

    private readonly Closure $log;

    public function __construct(
        private readonly PDO $mysql,
        private readonly Neo4jHttp $neo4j,
        string $archivoSentencias,
        private readonly int $lote = 1000,
        private readonly int $solapeMinutos = 10,
        ?Closure $log = null,
    ) {
        $this->sentencias = self::leerSentencias($archivoSentencias);
        $this->log = $log ?? static function (string $mensaje): void {};
    }

    /**
     * @return array{omitido?: string, pasos?: array<string, int>, reconciliacion?: array<string, array<string, mixed>>, resumen?: array<string, mixed>}
     */
    public function sincronizar(bool $completo = false): array
    {
        if ((int) $this->mysql->query("SELECT GET_LOCK('".self::CANDADO."', 0)")->fetchColumn() !== 1) {
            return ['omitido' => 'Ya hay otra sincronización en curso.'];
        }

        try {
            $pasos = [];
            foreach (self::PASOS as $paso => [$vista, $modo, $clave]) {
                $inicio = microtime(true);
                $pasos[$paso] = $modo === 'calendario'
                    ? $this->sincronizarCalendario($completo)
                    : $this->sincronizarPaso($paso, $vista, $modo, $clave, $completo);
                ($this->log)(sprintf('%-16s %6d filas  %.2f s', $paso, $pasos[$paso], microtime(true) - $inicio));
            }

            $reconciliacion = [];
            if ($completo) {
                foreach (self::RECONCILIAR as $sentencia => [$vista, $clave]) {
                    $ids = array_map('intval', $this->mysql->query("SELECT {$clave} FROM {$vista}")->fetchAll(PDO::FETCH_COLUMN));
                    $reconciliacion[$sentencia] = $this->cargar($sentencia, ['ids' => $ids]);
                }
                $reconciliacion['limpiar_grados'] = $this->cargar('limpiar_grados', []);
            }

            $resumen = $this->neo4j->consultar($this->sentencias['resumen'])[0] ?? [];

            return ['pasos' => $pasos, 'reconciliacion' => $reconciliacion, 'resumen' => $resumen];
        } finally {
            $this->mysql->query("SELECT RELEASE_LOCK('".self::CANDADO."')");
        }
    }

    private function sincronizarPaso(string $paso, string $vista, string $modo, string $clave, bool $completo): int
    {
        $incremental = $modo === 'incremental';
        $marca = $incremental && ! $completo ? $this->leerMarca($paso) : null;
        $nuevaMarca = $marca;
        $ultimaClave = null;
        $total = 0;
        $ahora = (string) $this->mysql->query('SELECT NOW()')->fetchColumn();

        do {
            $condiciones = [];
            $argumentos = [];
            if ($marca !== null) {
                $condiciones[] = 'fechaCambio >= DATE_SUB(?, INTERVAL '.$this->solapeMinutos.' MINUTE)';
                $argumentos[] = $marca;
            }
            if ($ultimaClave !== null) {
                $condiciones[] = "{$clave} > ?";
                $argumentos[] = $ultimaClave;
            }
            $sql = "SELECT * FROM {$vista}"
                .($condiciones === [] ? '' : ' WHERE '.implode(' AND ', $condiciones))
                ." ORDER BY {$clave} LIMIT ".$this->lote;

            $consulta = $this->mysql->prepare($sql);
            $consulta->execute($argumentos);
            $filas = $consulta->fetchAll(PDO::FETCH_ASSOC);
            if ($filas === []) {
                break;
            }

            $this->cargar($paso, ['filas' => $filas]);
            $total += count($filas);
            $ultimaClave = $filas[array_key_last($filas)][$clave];
            foreach ($filas as $fila) {
                $cambio = $fila['fechaCambio'] ?? null;
                if ($cambio !== null && ($nuevaMarca === null || strcmp((string) $cambio, (string) $nuevaMarca) > 0)) {
                    $nuevaMarca = (string) $cambio;
                }
            }
        } while (count($filas) === $this->lote);

        // La marca nunca pasa de la hora de esta sesión: los eventos de MySQL
        // escriben con la zona del servidor, y si es UTC su fechaCambio queda
        // horas adelante y los cambios hechos desde la app se saltarían.
        // Releer esas filas no duplica nada.
        if ($nuevaMarca !== null && strcmp($nuevaMarca, $ahora) > 0) {
            $nuevaMarca = $ahora;
        }

        if ($incremental) {
            $this->neo4j->consultar($this->sentencias['marca_guardar'], [
                'paso' => $paso,
                'marcaAgua' => $nuevaMarca,
                'cantidad' => $total,
            ]);
        }

        return $total;
    }

    /**
     * El calendario se envía completo por año (cambia con feriados, cierres
     * y reconfiguraciones de bimestres). En modo incremental se envían el año
     * anterior, el actual y el siguiente, más los años de MySQL que Neo4j
     * todavía no tiene (primera ejecución); en modo completo, todos los años.
     */
    private function sincronizarCalendario(bool $completo): int
    {
        $aniosMysql = array_map('intval', $this->mysql->query('SELECT anio FROM v_neo4j_anio ORDER BY anio')->fetchAll(PDO::FETCH_COLUMN));
        if ($completo) {
            $anios = $aniosMysql;
        } else {
            $actual = (int) $this->mysql->query('SELECT YEAR(fn_hoy())')->fetchColumn();
            $enNeo4j = array_map('intval', $this->neo4j->consultar($this->sentencias['anios_calendario'])[0]['anios'] ?? []);
            $anios = array_values(array_unique(array_merge(
                [$actual - 1, $actual, $actual + 1],
                array_diff($aniosMysql, $enNeo4j),
            )));
            sort($anios);
        }

        $total = 0;
        $consulta = $this->mysql->prepare('SELECT * FROM v_neo4j_calendario WHERE anio = ? ORDER BY clave');
        foreach ($anios as $anio) {
            $consulta->execute([$anio]);
            $filas = $consulta->fetchAll(PDO::FETCH_ASSOC);
            $this->cargar('calendario', ['filas' => $filas, 'anios' => [$anio]]);
            $total += count($filas);
        }

        return $total;
    }

    private function leerMarca(string $paso): ?string
    {
        $fila = $this->neo4j->consultar($this->sentencias['marca_leer'], ['paso' => $paso])[0] ?? [];
        $marca = $fila['marcaAgua'] ?? null;

        return $marca === null ? null : (string) $marca;
    }

    /**
     * Ejecuta una sentencia en su propia transacción y confirma solo si todas
     * las filas recibidas se aplicaron.
     *
     * @param  array<string, mixed>  $parametros
     * @return array<string, mixed>
     */
    private function cargar(string $sentencia, array $parametros): array
    {
        if (! isset($this->sentencias[$sentencia])) {
            throw new RuntimeException("No existe la sentencia «{$sentencia}» en el archivo de sincronización.");
        }

        $transaccion = $this->neo4j->iniciar();
        try {
            $filas = $this->neo4j->ejecutar($transaccion, $this->sentencias[$sentencia], $parametros);
            if ($filas === []) {
                throw new RuntimeException("Paso {$sentencia}: la sentencia no devolvió el conteo de filas aplicadas. Se revirtió el lote.");
            }
            $resultado = $filas[0];
            if (array_key_exists('filas', $parametros)
                && (! array_key_exists('recibidas', $resultado) || ! array_key_exists('aplicadas', $resultado))) {
                throw new RuntimeException("Paso {$sentencia}: la sentencia debe devolver las columnas recibidas y aplicadas. Se revirtió el lote.");
            }
            if (array_key_exists('recibidas', $resultado) && (int) $resultado['recibidas'] !== (int) $resultado['aplicadas']) {
                throw new RuntimeException(sprintf(
                    'Paso %s: de %d filas solo %d encontraron sus nodos relacionados en Neo4j. '
                    .'Se revirtió el lote; ejecute una sincronización completa si el problema continúa.',
                    $sentencia,
                    (int) $resultado['recibidas'],
                    (int) $resultado['aplicadas'],
                ));
            }
            $this->neo4j->confirmar($transaccion);

            return $resultado;
        } catch (Throwable $e) {
            $this->neo4j->revertir($transaccion);
            throw $e;
        }
    }

    /** @return array<string, string> nombre => texto Cypher */
    public static function leerSentencias(string $archivo): array
    {
        $texto = file_get_contents($archivo);
        if ($texto === false) {
            throw new RuntimeException("No se pudo leer {$archivo}.");
        }

        preg_match_all('~^// @(?:sentencia|consulta) ([\w-]+)[ \t]*$~m', $texto, $marcas, PREG_OFFSET_CAPTURE);
        $sentencias = [];
        $cantidad = count($marcas[0]);
        for ($k = 0; $k < $cantidad; $k++) {
            $inicio = $marcas[0][$k][1] + strlen($marcas[0][$k][0]);
            $fin = $k + 1 < $cantidad ? $marcas[0][$k + 1][1] : strlen($texto);
            // Se descartan las líneas de comentario o vacías al final del bloque
            // y el punto y coma final.
            $lineas = explode("\n", substr($texto, $inicio, $fin - $inicio));
            while ($lineas !== [] && preg_match('~^\s*(//.*)?$~', (string) end($lineas)) === 1) {
                array_pop($lineas);
            }
            $sentencias[$marcas[1][$k][0]] = trim(rtrim(trim(implode("\n", $lineas)), ';'));
        }

        return $sentencias;
    }
}
