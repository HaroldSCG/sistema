<?php

namespace App\Services;

use App\Enums\TipoBitacora;
use App\Neo4j\Neo4jHttp;
use App\Neo4j\SincronizadorNeo4j;
use App\Support\Bitacora;
use App\Support\TiempoReal;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Sincronización MySQL → Neo4j: la ejecuta (desde el comando programado o
 * desde la página), guarda cómo terminó la última y lee las marcas de agua
 * que el sincronizador deja en Neo4j.
 */
class SincronizacionNeo4jService
{
    public const ARCHIVO_ESQUEMA = 'database/bd/neo4j/database/neo4j/neo4j_esquema.cypher';

    public const ARCHIVO_SINCRONIZACION = 'database/bd/neo4j/database/neo4j/neo4j_sincronizacion.cypher';

    public const ARCHIVO_EXPORTACION = 'database/bd/neo4j/database/mysql/mysql_exportacion_neo4j.sql';

    /** Vistas de mysql_exportacion_neo4j.sql que lee el sincronizador. */
    public const VISTAS = [
        'v_neo4j_anio', 'v_neo4j_bimestre', 'v_neo4j_jornada', 'v_neo4j_nivel', 'v_neo4j_carrera',
        'v_neo4j_categoria', 'v_neo4j_calendario', 'v_neo4j_seccion', 'v_neo4j_estudiante',
        'v_neo4j_inscripcion', 'v_neo4j_asistencia', 'v_neo4j_justificacion', 'v_neo4j_actitudinal',
        'v_neo4j_incidencia', 'v_neo4j_suspension',
    ];

    /** Nombre de cada paso, en el orden en que corre. */
    public const PASOS = [
        'anios' => 'Años', 'bimestres' => 'Bimestres', 'jornadas' => 'Jornadas', 'niveles' => 'Niveles',
        'carreras' => 'Carreras', 'categorias' => 'Categorías', 'calendario' => 'Calendario',
        'secciones' => 'Secciones', 'estudiantes' => 'Estudiantes', 'inscripciones' => 'Inscripciones',
        'asistencias' => 'Asistencias', 'justificaciones' => 'Justificaciones',
        'actitudinal' => 'Punteos actitudinales', 'incidencias' => 'Incidencias', 'suspensiones' => 'Suspensiones',
    ];

    private const ULTIMA = 'neo4j.ultima_sincronizacion';

    /** Mismo candado que SincronizadorNeo4j (GET_LOCK es reentrante en la misma sesión). */
    private const CANDADO = 'asistencia_qr_neo4j';

    /** Tablas que nunca borran filas: su primer registro identifica la carga de MySQL. */
    private const HUELLA = ['Estudiante' => 'ID_estudiante', 'Historial_estudiante' => 'ID_historial', 'Asistencia' => 'ID_asistencia'];

    public function __construct(private readonly Neo4jHttp $neo4j) {}

    public function configurado(): bool
    {
        return filled(config('services.neo4j.clave'));
    }

    /** Null si Neo4j responde; si no, el motivo. */
    public function errorConexion(): ?string
    {
        if (! $this->configurado()) {
            return 'Falta la clave de Neo4j (NEO4J_CLAVE en .env).';
        }

        try {
            $this->neo4j->consultar('RETURN 1 AS ok');

            return null;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /** @return list<string> vistas v_neo4j_* que faltan en MySQL */
    public function vistasFaltantes(): array
    {
        $existentes = DB::table('information_schema.VIEWS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'like', 'v\_neo4j\_%')
            ->pluck('TABLE_NAME')
            ->all();

        return array_values(array_diff(self::VISTAS, $existentes));
    }

    /**
     * Ejecuta la sincronización y guarda cómo terminó. Si falla, guarda el
     * error y lo vuelve a lanzar.
     *
     * Desde cero vacía Neo4j antes de la carga completa. Pasa solo si MySQL
     * se recargó (otra instalación o una base de pruebas): los ID se repiten
     * con otros datos y Neo4j no se puede actualizar encima.
     *
     * @param  string  $origen  quién la pidió: un correo o "Comando"
     * @return array{omitido?: string, pasos?: array<string, int>, reconciliacion?: array<string, array<string, mixed>>, resumen?: array<string, mixed>}
     */
    public function ejecutar(bool $completo, string $origen, ?Closure $log = null, bool $desdeCero = false): array
    {
        $inicio = microtime(true);
        $log ??= static function (string $mensaje): void {};
        $registro = ['Fecha' => now()->toDateTimeString(), 'Modo' => $desdeCero ? 'Desde cero' : ($completo ? 'Completa' : 'Incremental'), 'Origen' => $origen];

        if ((int) DB::selectOne("SELECT GET_LOCK('".self::CANDADO."', 0) AS ok")->ok !== 1) {
            return ['omitido' => 'Ya hay otra sincronización en curso.'];
        }

        try {
            if ($faltan = $this->vistasFaltantes()) {
                throw new RuntimeException('Faltan las vistas de exportación en MySQL ('.implode(', ', $faltan).'). Ejecute '.self::ARCHIVO_EXPORTACION.'.');
            }

            $huella = $this->huellaMysql();
            if (! $desdeCero && $this->mysqlRecargada($huella)) {
                $log('MySQL se recargó desde la última sincronización: Neo4j se vacía y se carga desde cero.');
                $desdeCero = true;
                $registro['Modo'] = 'Desde cero';
            }

            if ($desdeCero) {
                $this->vaciarNeo4j();
                $completo = true;
            }

            if ($completo || ! $this->esquemaInstalado()) {
                $this->instalarEsquema();
            }

            $resultado = (new SincronizadorNeo4j(
                DB::connection()->getPdo(),
                $this->neo4j,
                base_path(self::ARCHIVO_SINCRONIZACION),
                log: $log,
            ))->sincronizar($completo);

            if (! isset($resultado['omitido'])) {
                $this->neo4j->consultar('MERGE (o:OrigenMysql {base: $base}) SET o.huella = $huella', [
                    'base' => DB::connection()->getDatabaseName(),
                    'huella' => json_encode($huella),
                ]);
            }
        } catch (Throwable $e) {
            $detalle = $e->getMessage().(str_contains($e->getMessage(), 'ConstraintValidationFailed')
                ? ' Neo4j tiene datos de otra carga de MySQL: use Reconstruir desde cero (Administración > Sincronización Neo4j) o php artisan neo4j:sincronizar --desde-cero.'
                : '');
            Cache::forever(self::ULTIMA, $registro + ['Duracion' => round(microtime(true) - $inicio, 1), 'Resultado' => 'Error', 'Detalle' => $detalle]);

            // La incremental corre cada 5 minutos: la misma falla se anota una vez cada 10.
            if (Bitacora::primeraVez('neo4j|'.$e->getMessage())) {
                Bitacora::registrar(TipoBitacora::Neo4j, 'La sincronización con Neo4j falló: '.mb_strimwidth($e->getMessage(), 0, 150, '…'), [
                    'Modo' => $registro['Modo'],
                    'Pedida por' => $registro['Origen'],
                    'Duración' => round(microtime(true) - $inicio, 1).' s',
                    'Error' => $detalle,
                ], nivel: 'error');
            }
            Bitacora::yaRegistrada($e);

            throw $detalle === $e->getMessage() ? $e : new RuntimeException($detalle, 0, $e);
        } finally {
            DB::selectOne("SELECT RELEASE_LOCK('".self::CANDADO."') AS ok");
        }

        if (isset($resultado['omitido'])) {
            return $resultado;
        }

        Cache::forever(self::ULTIMA, $registro + [
            'Duracion' => round(microtime(true) - $inicio, 1),
            'Resultado' => 'Correcta',
            'Detalle' => self::resumen($resultado['pasos'] ?? []),
        ]);

        // Las incrementales automáticas (cada 5 minutos y tras cada cambio) no se anotan.
        if ($registro['Modo'] !== 'Incremental' || ! in_array($origen, ['Comando', 'Tiempo real'], true)) {
            Bitacora::registrar(TipoBitacora::Neo4j, "Sincronización con Neo4j ({$registro['Modo']}) correcta", [
                'Modo' => $registro['Modo'],
                'Pedida por' => $origen,
                'Duración' => round(microtime(true) - $inicio, 1).' s',
                'Resultado' => self::resumen($resultado['pasos'] ?? []),
            ]);
        }

        TiempoReal::neo4jSincronizado();

        return $resultado;
    }

    /**
     * ID y fecha de creación del primer registro de cada tabla con historia
     * (null si está vacía). Una copia restaurada de la misma base da la misma
     * huella; una base cargada de nuevo, otra.
     *
     * @return array<string, ?string>
     */
    public function huellaMysql(): array
    {
        $huella = [];
        foreach (self::HUELLA as $tabla => $id) {
            $fila = DB::table($tabla)->orderBy($id)->first([$id, 'Fecha_creacion']);
            $huella[$tabla] = $fila ? $fila->{$id}.'|'.$fila->Fecha_creacion : null;
        }

        return $huella;
    }

    /**
     * Si la huella guardada en la última sincronización ya no coincide. Una
     * tabla que estaba vacía y ahora tiene filas no cuenta.
     *
     * @param  array<string, ?string>  $huella
     */
    public function mysqlRecargada(array $huella): bool
    {
        $guardada = $this->neo4j->consultar('MATCH (o:OrigenMysql {base: $base}) RETURN o.huella AS huella', [
            'base' => DB::connection()->getDatabaseName(),
        ])[0]['huella'] ?? null;

        foreach ((array) json_decode((string) $guardada, true) as $tabla => $valor) {
            if ($valor !== null && ($huella[$tabla] ?? null) !== $valor) {
                return true;
            }
        }

        return false;
    }

    /** Borra todo Neo4j por lotes; las restricciones e índices se quedan. */
    public function vaciarNeo4j(): void
    {
        do {
            $borrados = (int) ($this->neo4j->consultar('MATCH (n) WITH n LIMIT 5000 DETACH DELETE n RETURN count(*) AS n')[0]['n'] ?? 0);
        } while ($borrados > 0);
    }

    /**
     * Los catálogos fijos (estados de asistencia) solo existen si ya corrió
     * el esquema; con menos de 5 estados es un esquema anterior a Suspendido
     * o a Justificado y se vuelve a instalar (todo es IF NOT EXISTS o MERGE).
     * Sin su nodo de estado, la sentencia de asistencias descartaría esos días.
     */
    public function esquemaInstalado(): bool
    {
        return (int) ($this->neo4j->consultar('MATCH (e:EstadoAsistencia) RETURN count(e) AS n')[0]['n'] ?? 0) >= 5;
    }

    /**
     * Restricciones, índices y catálogos fijos de neo4j_esquema.cypher. Todo
     * usa IF NOT EXISTS o MERGE, así que se puede repetir.
     */
    public function instalarEsquema(): void
    {
        $texto = preg_replace('~^\s*//.*$~m', '', (string) file_get_contents(base_path(self::ARCHIVO_ESQUEMA)));

        foreach (preg_split('~;\s*$~m', $texto) as $sentencia) {
            if (trim($sentencia) !== '') {
                $this->neo4j->consultar(trim($sentencia));
            }
        }
    }

    /** @return array{Fecha: string, Modo: string, Origen: string, Duracion: float, Resultado: string, Detalle: string}|null */
    public function ultima(): ?array
    {
        return Cache::get(self::ULTIMA);
    }

    /**
     * Marca de agua de cada paso incremental guardada en Neo4j.
     *
     * @return list<array{Paso: string, Marca: ?string, Ejecucion: ?string, Filas: ?int}>
     */
    public function marcas(): array
    {
        $filas = collect($this->neo4j->consultar(
            'MATCH (s:Sincronizacion) RETURN s.paso AS paso, toString(s.marcaAgua) AS marca,
                    toString(datetime({datetime: s.ultimaEjecucion, timezone: $zona})) AS ejecucion, s.filasUltimaEjecucion AS filas',
            ['zona' => config('app.timezone')],
        ))->keyBy('paso');

        return collect(self::PASOS)
            ->filter(fn ($nombre, $paso) => $filas->has($paso))
            ->map(fn ($nombre, $paso) => [
                'Paso' => $nombre,
                'Marca' => $filas[$paso]['marca'],
                'Ejecucion' => $filas[$paso]['ejecucion'] ? substr($filas[$paso]['ejecucion'], 0, 19) : null,
                'Filas' => $filas[$paso]['filas'],
            ])
            ->values()
            ->all();
    }

    /** @return array<string, int> conteo de nodos por tipo en Neo4j */
    public function conteos(): array
    {
        $sentencias = SincronizadorNeo4j::leerSentencias(base_path(self::ARCHIVO_SINCRONIZACION));

        return array_map('intval', $this->neo4j->consultar($sentencias['resumen'])[0] ?? []);
    }

    /** @param  array<string, int>  $pasos */
    public static function resumen(array $pasos): string
    {
        $cambios = array_filter($pasos, fn ($filas, $paso) => $filas > 0 && ! in_array($paso, ['calendario', 'anios', 'bimestres', 'jornadas', 'niveles', 'carreras', 'categorias'], true), ARRAY_FILTER_USE_BOTH);

        return $cambios === []
            ? 'Sin cambios en estudiantes, inscripciones, asistencia ni control actitudinal.'
            : 'Filas enviadas: '.implode(', ', array_map(fn ($paso, $filas) => mb_strtolower(self::PASOS[$paso])." {$filas}", array_keys($cambios), $cambios)).'.';
    }
}
