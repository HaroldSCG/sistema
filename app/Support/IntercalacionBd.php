<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Deja la base con una sola intercalación, utf8mb4_unicode_ci: la de las
 * tablas de los scripts y la de la conexión de Laravel (config/database.php).
 *
 * MySQL 8 crea las bases con utf8mb4_0900_ai_ci si no se indica otra. Los
 * procedimientos, funciones y triggers toman la intercalación de la base al
 * crearse para sus variables y parámetros, así que en una base creada a mano
 * una comparación entre una variable y una columna falla con el error 1267
 * (Illegal mix of collations). Esta clase cambia la base, convierte las
 * tablas que tengan otra intercalación y vuelve a crear, con su mismo texto,
 * los objetos que se crearon con otra: así toman la correcta.
 */
class IntercalacionBd
{
    public const CHARSET = 'utf8mb4';

    public const INTERCALACION = 'utf8mb4_unicode_ci';

    public function __construct(private ?Connection $conexion = null)
    {
        $this->conexion ??= DB::connection();
    }

    public function aplica(): bool
    {
        return $this->conexion->getDriverName() === 'mysql';
    }

    /**
     * Lo que no tiene la intercalación de la app, por tipo de objeto.
     *
     * @return array{base: ?string, tablas: list<string>, rutinas: list<string>, triggers: list<string>, eventos: list<string>, vistas: list<string>}
     */
    public function diferencias(): array
    {
        $vacio = ['base' => null, 'tablas' => [], 'rutinas' => [], 'triggers' => [], 'eventos' => [], 'vistas' => []];

        if (! $this->aplica()) {
            return $vacio;
        }

        $base = $this->conexion->getDatabaseName();
        $i = self::INTERCALACION;
        $nombres = fn (string $sql, array $valores) => array_map(fn ($f) => (string) $f->nombre, $this->conexion->select($sql, $valores));

        $intercalacionBase = $this->conexion->selectOne('SELECT DEFAULT_COLLATION_NAME AS c FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$base])->c;

        return [
            'base' => $intercalacionBase === $i ? null : $intercalacionBase,
            'tablas' => $nombres("SELECT DISTINCT t.TABLE_NAME AS nombre
                FROM information_schema.TABLES t
                LEFT JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
                WHERE t.TABLE_SCHEMA = ? AND t.TABLE_TYPE = 'BASE TABLE'
                  AND (t.TABLE_COLLATION <> ? OR c.COLLATION_NAME <> ?)
                ORDER BY t.TABLE_NAME", [$base, $i, $i]),
            'rutinas' => $nombres('SELECT ROUTINE_NAME AS nombre FROM information_schema.ROUTINES
                WHERE ROUTINE_SCHEMA = ? AND (DATABASE_COLLATION <> ? OR COLLATION_CONNECTION <> ?) ORDER BY ROUTINE_NAME', [$base, $i, $i]),
            'triggers' => $nombres('SELECT TRIGGER_NAME AS nombre FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA = ? AND (DATABASE_COLLATION <> ? OR COLLATION_CONNECTION <> ?) ORDER BY TRIGGER_NAME', [$base, $i, $i]),
            'eventos' => $nombres('SELECT EVENT_NAME AS nombre FROM information_schema.EVENTS
                WHERE EVENT_SCHEMA = ? AND (DATABASE_COLLATION <> ? OR COLLATION_CONNECTION <> ?) ORDER BY EVENT_NAME', [$base, $i, $i]),
            'vistas' => $nombres('SELECT TABLE_NAME AS nombre FROM information_schema.VIEWS
                WHERE TABLE_SCHEMA = ? AND COLLATION_CONNECTION <> ? ORDER BY TABLE_NAME', [$base, $i]),
        ];
    }

    public function enOrden(): bool
    {
        $d = $this->diferencias();

        return $d['base'] === null && $d['tablas'] === [] && $d['rutinas'] === [] && $d['triggers'] === [] && $d['eventos'] === [] && $d['vistas'] === [];
    }

    /**
     * Corrige lo que muestre diferencias(). Antes de borrar cualquier objeto
     * guarda todas las definiciones en storage/app/respaldos.
     *
     * @return array<string, int> cuántos objetos de cada tipo se corrigieron
     */
    public function normalizar(): array
    {
        $d = $this->diferencias();
        $hechos = ['base' => 0, 'tablas' => 0, 'rutinas' => 0, 'triggers' => 0, 'eventos' => 0, 'vistas' => 0];

        if (! $this->aplica()) {
            return $hechos;
        }

        $base = $this->conexion->getDatabaseName();
        $this->conexion->statement('SET NAMES '.self::CHARSET.' COLLATE '.self::INTERCALACION);

        if ($d['base'] !== null) {
            $this->conexion->statement('ALTER DATABASE '.$this->id($base).' CHARACTER SET '.self::CHARSET.' COLLATE '.self::INTERCALACION);
            $hechos['base'] = 1;
        }

        if ($d['tablas'] !== []) {
            $this->conexion->statement('SET FOREIGN_KEY_CHECKS = 0');
            try {
                foreach ($d['tablas'] as $tabla) {
                    $this->conexion->statement('ALTER TABLE '.$this->id($tabla).' CONVERT TO CHARACTER SET '.self::CHARSET.' COLLATE '.self::INTERCALACION);
                    $hechos['tablas']++;
                }
            } finally {
                $this->conexion->statement('SET FOREIGN_KEY_CHECKS = 1');
            }
        }

        $objetos = [
            ...array_map(fn ($n) => $this->rutina($n), $d['rutinas']),
            ...$this->triggers($d['triggers']),
            ...array_map(fn ($n) => $this->evento($n), $d['eventos']),
        ];
        $vistas = array_map(fn ($n) => $this->vista($n), $d['vistas']);

        if ($objetos === [] && $vistas === []) {
            return $hechos;
        }

        $respaldo = $this->respaldar($base, [...$objetos, ...$vistas]);
        $modoOriginal = $this->conexion->selectOne('SELECT @@SESSION.sql_mode AS m, @@SESSION.time_zone AS z');

        try {
            foreach ($objetos as $o) {
                $this->conexion->statement('SET SESSION sql_mode = ?', [$o['sql_mode']]);
                $this->conexion->statement('SET SESSION time_zone = ?', [$o['time_zone'] ?? $modoOriginal->z]);
                $this->conexion->unprepared("DROP {$o['tipo']} IF EXISTS ".$this->id($o['nombre']));
                $this->conexion->unprepared($o['sql']);
                $hechos[$o['grupo']]++;
            }

            foreach ($vistas as $o) {
                $this->conexion->statement('SET SESSION sql_mode = ?', [$o['sql_mode']]);
                $this->conexion->unprepared($o['sql']);
                $hechos['vistas']++;
            }
        } catch (Throwable $e) {
            throw new RuntimeException("No se pudo volver a crear un objeto de la base: {$e->getMessage()} Las definiciones originales están en {$respaldo}.", 0, $e);
        } finally {
            $this->conexion->statement('SET SESSION sql_mode = ?', [$modoOriginal->m]);
            $this->conexion->statement('SET SESSION time_zone = ?', [$modoOriginal->z]);
        }

        return $hechos;
    }

    /** @return array{grupo: string, tipo: string, nombre: string, sql: string, sql_mode: string} */
    private function rutina(string $nombre): array
    {
        $tipo = $this->conexion->selectOne(
            'SELECT ROUTINE_TYPE AS t FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_NAME = ?',
            [$this->conexion->getDatabaseName(), $nombre],
        )->t;
        $fila = (array) $this->conexion->selectOne("SHOW CREATE {$tipo} ".$this->id($nombre));
        $clave = $tipo === 'FUNCTION' ? 'Create Function' : 'Create Procedure';

        return ['grupo' => 'rutinas', 'tipo' => $tipo, 'nombre' => $nombre, 'sql' => $this->sinDefiner($this->exigir($fila[$clave] ?? null, $nombre)), 'sql_mode' => $fila['sql_mode']];
    }

    /**
     * Los triggers de una misma tabla, momento y operación se ejecutan en
     * orden de creación: si uno se vuelve a crear, se recrea todo su grupo
     * en el orden original.
     *
     * @param  list<string>  $nombres
     * @return list<array{grupo: string, tipo: string, nombre: string, sql: string, sql_mode: string}>
     */
    private function triggers(array $nombres): array
    {
        if ($nombres === []) {
            return [];
        }

        $todos = $this->conexion->select(
            'SELECT TRIGGER_NAME AS nombre, EVENT_OBJECT_TABLE AS tabla, ACTION_TIMING AS momento, EVENT_MANIPULATION AS operacion
               FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?
              ORDER BY EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER',
            [$this->conexion->getDatabaseName()],
        );
        $grupo = fn ($t) => "{$t->tabla}|{$t->momento}|{$t->operacion}";
        $grupos = array_flip(array_map($grupo, array_filter($todos, fn ($t) => in_array($t->nombre, $nombres, true))));

        $resultado = [];
        foreach ($todos as $t) {
            if (isset($grupos[$grupo($t)])) {
                $fila = (array) $this->conexion->selectOne('SHOW CREATE TRIGGER '.$this->id($t->nombre));
                $resultado[] = ['grupo' => 'triggers', 'tipo' => 'TRIGGER', 'nombre' => $t->nombre, 'sql' => $this->sinDefiner($this->exigir($fila['SQL Original Statement'] ?? null, $t->nombre)), 'sql_mode' => $fila['sql_mode']];
            }
        }

        return $resultado;
    }

    /** @return array{grupo: string, tipo: string, nombre: string, sql: string, sql_mode: string, time_zone: string} */
    private function evento(string $nombre): array
    {
        $fila = (array) $this->conexion->selectOne('SHOW CREATE EVENT '.$this->id($nombre));

        return ['grupo' => 'eventos', 'tipo' => 'EVENT', 'nombre' => $nombre, 'sql' => $this->sinDefiner($this->exigir($fila['Create Event'] ?? null, $nombre)), 'sql_mode' => $fila['sql_mode'], 'time_zone' => $fila['time_zone']];
    }

    /** @return array{grupo: string, tipo: string, nombre: string, sql: string, sql_mode: string} */
    private function vista(string $nombre): array
    {
        $fila = (array) $this->conexion->selectOne('SHOW CREATE VIEW '.$this->id($nombre));
        $sql = preg_replace('/^CREATE\s/i', 'CREATE OR REPLACE ', $this->sinDefiner($this->exigir($fila['Create View'] ?? null, $nombre)), 1);
        // Las vistas no guardan su sql_mode: se usa el de los scripts, que es el que guardaron las rutinas.
        $modo = $this->conexion->selectOne('SELECT SQL_MODE AS m FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? LIMIT 1', [$this->conexion->getDatabaseName()])?->m
            ?? $this->conexion->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

        return ['grupo' => 'vistas', 'tipo' => 'VIEW', 'nombre' => $nombre, 'sql' => $sql, 'sql_mode' => $modo];
    }

    private function exigir(?string $sql, string $nombre): string
    {
        if (blank($sql)) {
            throw new RuntimeException("No se puede leer la definición de {$nombre}: el usuario de la base necesita permiso para verla (por ejemplo, conectarse como su creador).");
        }

        return $sql;
    }

    /** Sin DEFINER, el objeto queda a nombre del usuario que lo vuelve a crear. */
    private function sinDefiner(string $sql): string
    {
        return preg_replace('/\sDEFINER\s*=\s*(`(?:[^`]|``)*`|\'[^\']*\'|\S+)@(`(?:[^`]|``)*`|\'[^\']*\'|\S+)/i', '', $sql, 1);
    }

    /** @param  list<array{tipo: string, nombre: string, sql: string, sql_mode: string}>  $objetos */
    private function respaldar(string $base, array $objetos): string
    {
        $ruta = 'respaldos/intercalacion-'.$base.'-'.now()->format('Ymd-His').'.sql';
        $texto = "-- Definiciones de {$base} antes de normalizar la intercalación.\n";
        foreach ($objetos as $o) {
            $texto .= "\n-- {$o['tipo']} {$o['nombre']} (sql_mode: {$o['sql_mode']})\nDELIMITER $$\n{$o['sql']}$$\nDELIMITER ;\n";
        }
        Storage::disk('local')->put($ruta, $texto);

        return Storage::disk('local')->path($ruta);
    }

    private function id(string $nombre): string
    {
        return '`'.str_replace('`', '``', $nombre).'`';
    }
}
