<?php

namespace App\Services;

use App\Enums\TipoBitacora;
use App\Support\Bitacora;
use Closure;
use FilesystemIterator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Respaldos del sistema (config/respaldos.php). Un respaldo es un .zip con:
 *
 * - base_datos.sql: mysqldump de toda la base, con procedimientos,
 *   funciones, triggers, eventos y vistas.
 * - archivos/<carpeta>/...: designs/, storage/app y public/img/reportes.
 * - entorno/.env: la configuración (APP_KEY, contraseñas).
 * - respaldo.json: cuándo, quién y qué contiene.
 *
 * Neo4j no se respalda: se reconstruye desde MySQL.
 */
class RespaldoService
{
    public const PATRON = '/^respaldo_[0-9A-Za-z_-]+\.zip$/';

    public const SQL = 'base_datos.sql';

    public const MANIFIESTO = 'respaldo.json';

    public const ENV = 'entorno/.env';

    public function carpeta(): string
    {
        return rtrim((string) config('respaldos.ruta'), '/\\');
    }

    /**
     * Crea un respaldo y borra los más antiguos que pasen del límite.
     *
     * @param  string  $origen  quién lo pidió: un correo, "Programado" o "Comando"
     * @param  string|null  $etiqueta  se agrega al nombre (antes-de-restaurar)
     * @return array{nombre: string, ruta: string, tamano: int, eliminados: list<string>, segundos: float}
     */
    public function crear(string $origen, ?string $etiqueta = null, ?Closure $log = null): array
    {
        $log ??= static function (string $mensaje): void {};
        $inicio = microtime(true);
        @set_time_limit(0);

        $carpeta = $this->carpeta();
        if (! is_dir($carpeta) && ! @mkdir($carpeta, 0750, true) && ! is_dir($carpeta)) {
            throw new RuntimeException("No se pudo crear la carpeta de respaldos {$carpeta}.");
        }
        if (! is_writable($carpeta)) {
            throw new RuntimeException("El servidor no tiene permiso de escritura en {$carpeta}.");
        }

        $nombre = 'respaldo_'.now()->format('Y-m-d_His').($etiqueta ? '_'.Str::slug($etiqueta) : '').'.zip';
        $destino = $carpeta.DIRECTORY_SEPARATOR.$nombre;
        $temporal = $this->carpetaTemporal();

        try {
            $log('Exportando la base de datos…');
            $sql = $temporal.DIRECTORY_SEPARATOR.self::SQL;
            $this->exportarBase($sql);

            $log('Comprimiendo la base y los archivos…');
            $zip = new ZipArchive;
            if ($zip->open($destino.'.parcial', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("No se pudo crear {$destino}.");
            }

            $zip->addFile($sql, self::SQL);

            $archivos = 0;
            foreach ($this->carpetasRespaldadas() as $enZip => $ruta) {
                $archivos += $this->agregarCarpeta($zip, $ruta, 'archivos/'.$enZip);
            }

            $env = base_path('.env');
            if (is_file($env)) {
                $zip->addFile($env, self::ENV);
            }

            $manifiesto = [
                'fecha' => now()->format('Y-m-d H:i:s'),
                'origen' => $origen,
                'aplicacion' => config('app.name'),
                'base' => config('database.connections.mysql.database'),
                'mysql' => $this->versionServidor(),
                'tamanoSql' => filesize($sql),
                'sha256Sql' => hash_file('sha256', $sql),
                'archivos' => $archivos,
                'carpetas' => array_keys($this->carpetasRespaldadas()),
                'env' => is_file($env),
            ];
            $zip->addFromString(self::MANIFIESTO, json_encode($manifiesto, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $zip->setArchiveComment(json_encode(['fecha' => $manifiesto['fecha'], 'origen' => $origen], JSON_UNESCAPED_UNICODE));

            if (! $zip->close()) {
                throw new RuntimeException('No se pudo terminar el archivo .zip: '.$zip->getStatusString());
            }

            rename($destino.'.parcial', $destino);
        } catch (Throwable $e) {
            @unlink($destino.'.parcial');
            Bitacora::registrar(TipoBitacora::Respaldo, 'El respaldo falló: '.mb_strimwidth($e->getMessage(), 0, 150, '…'), [
                'Origen' => $origen,
                'Error' => $e->getMessage(),
            ], nivel: 'error', usuario: $this->usuario($origen));

            throw $e;
        } finally {
            $this->borrarCarpeta($temporal);
        }

        $eliminados = $this->depurar($nombre);
        $tamano = (int) filesize($destino);
        $segundos = round(microtime(true) - $inicio, 1);

        Bitacora::registrar(TipoBitacora::Respaldo, "Respaldo creado: {$nombre}", [
            'Origen' => $origen,
            'Tamaño' => self::tamanoLegible($tamano),
            'Duración' => "{$segundos} s",
            'Respaldos antiguos eliminados' => $eliminados === [] ? null : implode(', ', $eliminados),
        ], ['archivo' => $nombre], usuario: $this->usuario($origen));

        return ['nombre' => $nombre, 'ruta' => $destino, 'tamano' => $tamano, 'eliminados' => $eliminados, 'segundos' => $segundos];
    }

    /**
     * Respaldos en la carpeta, del más reciente al más antiguo.
     *
     * @return list<array{nombre: string, fecha: string, tamano: int, origen: ?string}>
     */
    public function lista(): array
    {
        $carpeta = $this->carpeta();
        if (! is_dir($carpeta)) {
            return [];
        }

        $respaldos = [];
        foreach (scandir($carpeta) ?: [] as $nombre) {
            $ruta = $carpeta.DIRECTORY_SEPARATOR.$nombre;
            if (! preg_match(self::PATRON, $nombre) || ! is_file($ruta)) {
                continue;
            }

            $comentario = null;
            $zip = new ZipArchive;
            if ($zip->open($ruta, ZipArchive::RDONLY) === true) {
                $comentario = json_decode((string) $zip->getArchiveComment(), true);
                $zip->close();
            }

            $respaldos[] = [
                'nombre' => $nombre,
                'fecha' => $comentario['fecha'] ?? Carbon::createFromTimestamp((int) filemtime($ruta))->format('Y-m-d H:i:s'),
                'tamano' => (int) filesize($ruta),
                'origen' => $comentario['origen'] ?? null,
            ];
        }

        usort($respaldos, fn (array $a, array $b) => strcmp($b['fecha'], $a['fecha']) ?: strcmp($b['nombre'], $a['nombre']));

        return $respaldos;
    }

    /** Ruta del respaldo; null si el nombre no es de un respaldo o no existe. */
    public function ruta(string $nombre): ?string
    {
        if (! preg_match(self::PATRON, $nombre)) {
            return null;
        }

        $ruta = $this->carpeta().DIRECTORY_SEPARATOR.$nombre;

        return is_file($ruta) ? $ruta : null;
    }

    public function eliminar(string $nombre, string $usuario): void
    {
        $ruta = $this->ruta($nombre) ?? throw new RuntimeException("No existe el respaldo {$nombre}.");

        if (! @unlink($ruta)) {
            throw new RuntimeException("No se pudo eliminar {$nombre}: revise los permisos de la carpeta.");
        }

        Bitacora::registrar(TipoBitacora::Respaldo, "Respaldo eliminado: {$nombre}", null, ['archivo' => $nombre], usuario: $usuario);
    }

    /**
     * Contenido de respaldo.json de un respaldo.
     *
     * @return array<string, mixed>
     */
    public function manifiesto(string $nombre): array
    {
        $ruta = $this->ruta($nombre) ?? throw new RuntimeException("No existe el respaldo {$nombre}.");
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("{$nombre} no es un .zip válido.");
        }

        $manifiesto = json_decode((string) $zip->getFromName(self::MANIFIESTO), true);
        $tieneSql = $zip->locateName(self::SQL) !== false;
        $zip->close();

        if (! is_array($manifiesto) || ! $tieneSql) {
            throw new RuntimeException("{$nombre} no es un respaldo del sistema (le falta ".self::MANIFIESTO.' o '.self::SQL.').');
        }

        return $manifiesto;
    }

    /**
     * Restaura un respaldo: borra la base y la vuelve a crear con el .sql,
     * y copia los archivos encima de los actuales. El .env solo se restaura
     * si se pide (queda una copia del actual en .env.antes-de-restaurar).
     *
     * @param  string|null  $usuario  usuario de MySQL con permiso para borrar y crear la base (por defecto el de la app)
     * @return array{base: string, archivos: int, env: bool}
     */
    public function restaurar(string $nombre, ?string $usuario = null, ?string $clave = null, bool $conArchivos = true, bool $conEnv = false, ?Closure $log = null): array
    {
        $log ??= static function (string $mensaje): void {};
        @set_time_limit(0);

        $manifiesto = $this->manifiesto($nombre);
        $temporal = $this->carpetaTemporal();

        try {
            $log('Descomprimiendo…');
            $zip = new ZipArchive;
            if ($zip->open((string) $this->ruta($nombre), ZipArchive::RDONLY) !== true || ! $zip->extractTo($temporal)) {
                throw new RuntimeException("No se pudo descomprimir {$nombre}.");
            }
            $zip->close();

            $sql = $temporal.DIRECTORY_SEPARATOR.self::SQL;
            if (isset($manifiesto['sha256Sql']) && hash_file('sha256', $sql) !== $manifiesto['sha256Sql']) {
                throw new RuntimeException('El archivo de la base dentro del respaldo está dañado (no coincide su huella).');
            }

            $log('Preparando el archivo de la base…');
            $limpio = $temporal.DIRECTORY_SEPARATOR.'base_sin_definer.sql';
            $this->quitarDefiner($sql, $limpio);

            $base = (string) config('database.connections.mysql.database');
            $log("Recreando la base {$base}…");
            DB::disconnect('mysql');
            $this->mysql(['-e', sprintf('DROP DATABASE IF EXISTS `%1$s`; CREATE DATABASE `%1$s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;', str_replace('`', '``', $base))], $usuario, $clave);

            $log('Cargando la base (puede tardar unos minutos)…');
            $this->mysql([$base], $usuario, $clave, $limpio);

            $archivos = 0;
            if ($conArchivos) {
                $log('Copiando los archivos…');
                foreach ($this->carpetasRespaldadas() as $enZip => $ruta) {
                    $origen = $temporal.DIRECTORY_SEPARATOR.'archivos'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $enZip);
                    if (is_dir($origen)) {
                        $archivos += $this->copiarCarpeta($origen, $ruta);
                    }
                }
            }

            $env = false;
            $envRespaldo = $temporal.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, self::ENV);
            if ($conEnv && is_file($envRespaldo)) {
                $actual = base_path('.env');
                if (is_file($actual)) {
                    copy($actual, base_path('.env.antes-de-restaurar'));
                }
                copy($envRespaldo, $actual);
                $env = true;
            }
        } finally {
            $this->borrarCarpeta($temporal);
        }

        DB::purge('mysql');
        Bitacora::registrar(TipoBitacora::Respaldo, "Respaldo restaurado: {$nombre}", [
            'Fecha del respaldo' => $manifiesto['fecha'] ?? null,
            'Archivos copiados' => (string) $archivos,
            '.env restaurado' => $env ? 'Sí' : 'No',
        ], ['archivo' => $nombre], nivel: 'aviso', usuario: 'Comando');

        return ['base' => $base, 'archivos' => $archivos, 'env' => $env];
    }

    /** Versión de mysqldump, o null si no se encuentra el programa. */
    public function versionMysqldump(): ?string
    {
        try {
            $proceso = new Process([(string) config('respaldos.mysqldump'), '--version']);
            $proceso->setTimeout(15);
            $proceso->run();

            return $proceso->isSuccessful() ? trim($proceso->getOutput()) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, string> nombre dentro del .zip => carpeta */
    public function carpetasRespaldadas(): array
    {
        return array_map(fn ($ruta) => rtrim((string) $ruta, '/\\'), (array) config('respaldos.carpetas', []));
    }

    public static function tamanoLegible(int $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB'] as $i => $unidad) {
            if ($bytes < 1024 ** ($i + 1) || $unidad === 'GB') {
                return ($i === 0 ? $bytes : number_format($bytes / 1024 ** $i, 1)).' '.$unidad;
            }
        }

        return "{$bytes} B";
    }

    protected function exportarBase(string $archivo): void
    {
        $base = (string) config('database.connections.mysql.database');
        $credenciales = $this->archivoCredenciales();

        try {
            $proceso = new Process([
                (string) config('respaldos.mysqldump'),
                // Tiene que ser la primera opción.
                '--defaults-extra-file='.$credenciales,
                '--single-transaction',
                '--quick',
                '--routines',
                '--triggers',
                '--events',
                '--hex-blob',
                '--no-tablespaces',
                '--default-character-set=utf8mb4',
                '--result-file='.$archivo,
                $base,
            ]);
            $proceso->setTimeout((int) config('respaldos.tiempo_maximo', 1800));

            try {
                $proceso->run();
            } catch (Throwable $e) {
                throw new RuntimeException('No se pudo ejecutar mysqldump ('.config('respaldos.mysqldump').'). Revise RESPALDOS_MYSQLDUMP en .env: '.$e->getMessage(), 0, $e);
            }

            if (! $proceso->isSuccessful()) {
                throw new RuntimeException('mysqldump falló: '.$this->salidaError($proceso));
            }
        } finally {
            @unlink($credenciales);
        }

        clearstatcache(true, $archivo);
        if (! is_file($archivo) || filesize($archivo) === 0) {
            throw new RuntimeException('mysqldump no generó el archivo de la base.');
        }

        // mysqldump termina el archivo con esta línea: sin ella, el respaldo quedó a medias.
        $final = file_get_contents($archivo, false, null, max(0, filesize($archivo) - 200));
        if (! str_contains((string) $final, 'Dump completed')) {
            throw new RuntimeException('El archivo de la base quedó incompleto.');
        }
    }

    /**
     * Ejecuta un script .sql sobre la base del .env (DB_DATABASE, DB_HOST, DB_PORT)
     * con el cliente mysql. Sin usuario, usa el de la app.
     */
    public function ejecutarScript(string $archivo, ?string $usuario = null, ?string $clave = null): void
    {
        $this->mysql([(string) config('database.connections.mysql.database')], $usuario, $clave, $archivo);
    }

    /**
     * Ejecuta el cliente mysql con los argumentos y, si se indica, un archivo como entrada.
     *
     * @param  list<string>  $argumentos
     */
    protected function mysql(array $argumentos, ?string $usuario, ?string $clave, ?string $entrada = null): void
    {
        $credenciales = $this->archivoCredenciales($usuario, $clave);
        $flujo = null;

        try {
            $proceso = new Process([
                (string) config('respaldos.mysql'),
                '--defaults-extra-file='.$credenciales,
                '--default-character-set=utf8mb4',
                ...$argumentos,
            ]);
            $proceso->setTimeout((int) config('respaldos.tiempo_maximo', 1800));

            if ($entrada !== null) {
                $flujo = fopen($entrada, 'rb');
                $proceso->setInput($flujo);
            }

            try {
                $proceso->run();
            } catch (Throwable $e) {
                throw new RuntimeException('No se pudo ejecutar mysql ('.config('respaldos.mysql').'). Revise RESPALDOS_MYSQL en .env: '.$e->getMessage(), 0, $e);
            }

            if (! $proceso->isSuccessful()) {
                throw new RuntimeException('mysql falló: '.$this->salidaError($proceso));
            }
        } finally {
            if (is_resource($flujo)) {
                fclose($flujo);
            }
            @unlink($credenciales);
        }
    }

    /**
     * Archivo de opciones de MySQL con el usuario y la contraseña, para no
     * pasarlos en la línea de comandos (los vería cualquiera con ps).
     */
    protected function archivoCredenciales(?string $usuario = null, ?string $clave = null): string
    {
        $conexion = config('database.connections.mysql');
        $comillas = fn (?string $valor) => '"'.addcslashes((string) $valor, '\\"').'"';

        $lineas = ['[client]', 'user='.$comillas($usuario ?? $conexion['username'])];
        $lineas[] = 'password='.$comillas($usuario !== null ? $clave : $conexion['password']);
        if (filled($conexion['unix_socket'] ?? null)) {
            $lineas[] = 'socket='.$comillas($conexion['unix_socket']);
        } else {
            $lineas[] = 'host='.$comillas($conexion['host']);
            $lineas[] = 'port='.(int) $conexion['port'];
        }

        $archivo = tempnam(sys_get_temp_dir(), 'resp');
        if ($archivo === false) {
            throw new RuntimeException('No se pudo crear un archivo temporal.');
        }
        @chmod($archivo, 0600);
        file_put_contents($archivo, implode(PHP_EOL, $lineas).PHP_EOL);

        return $archivo;
    }

    /** El error de mysqldump o mysql sin la advertencia de contraseña. */
    protected function salidaError(Process $proceso): string
    {
        $lineas = array_filter(
            preg_split('/\R/', trim($proceso->getErrorOutput()."\n".$proceso->getOutput())) ?: [],
            fn (string $linea) => $linea !== '' && ! str_contains($linea, 'Using a password on the command line'),
        );

        return mb_strimwidth(implode(' ', $lineas) ?: 'código de salida '.$proceso->getExitCode(), 0, 500, '…');
    }

    /**
     * Copia el .sql sin las cláusulas DEFINER=`usuario`@`host`: así los
     * procedimientos, triggers, eventos y vistas se crean con el usuario que
     * restaura, aunque el original no exista en este servidor.
     */
    protected function quitarDefiner(string $origen, string $destino): void
    {
        $entrada = fopen($origen, 'rb');
        $salida = fopen($destino, 'wb');

        while (($linea = fgets($entrada)) !== false) {
            if (str_contains($linea, 'DEFINER=')) {
                $linea = (string) preg_replace('/DEFINER=`(?:[^`]|``)*`@`(?:[^`]|``)*`\s*/', '', $linea);
            }
            fwrite($salida, $linea);
        }

        fclose($entrada);
        fclose($salida);
    }

    /** Borra los respaldos más antiguos que pasen de 'conservar'. @return list<string> */
    protected function depurar(string $nuevo): array
    {
        $conservar = (int) config('respaldos.conservar', 14);
        if ($conservar <= 0) {
            return [];
        }

        $eliminados = [];
        foreach (array_slice($this->lista(), $conservar) as $respaldo) {
            if ($respaldo['nombre'] !== $nuevo && @unlink($this->carpeta().DIRECTORY_SEPARATOR.$respaldo['nombre'])) {
                $eliminados[] = $respaldo['nombre'];
            }
        }

        return $eliminados;
    }

    protected function agregarCarpeta(ZipArchive $zip, string $carpeta, string $prefijo): int
    {
        if (! is_dir($carpeta)) {
            return 0;
        }

        $excluir = array_map(fn ($r) => $this->normalizar((string) $r), (array) config('respaldos.excluir', []));
        $excluir[] = $this->normalizar($this->carpeta());
        $base = $this->normalizar($carpeta);
        $cantidad = 0;

        $iterador = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($carpeta, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $archivo */
        foreach ($iterador as $archivo) {
            $ruta = $this->normalizar($archivo->getPathname());

            foreach ($excluir as $fuera) {
                if ($ruta === $fuera || str_starts_with($ruta, $fuera.'/')) {
                    continue 2;
                }
            }

            if ($archivo->isFile() && ! $archivo->isLink()) {
                $zip->addFile($archivo->getPathname(), $prefijo.substr($ruta, strlen($base)));
                $cantidad++;
            }
        }

        return $cantidad;
    }

    protected function copiarCarpeta(string $origen, string $destino): int
    {
        $cantidad = 0;
        $base = strlen($this->normalizar($origen));
        $iterador = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($origen, FilesystemIterator::SKIP_DOTS));

        foreach ($iterador as $archivo) {
            $relativa = substr($this->normalizar($archivo->getPathname()), $base);
            $final = $destino.str_replace('/', DIRECTORY_SEPARATOR, $relativa);
            if (! is_dir(dirname($final))) {
                @mkdir(dirname($final), 0755, true);
            }
            if (copy($archivo->getPathname(), $final)) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    protected function carpetaTemporal(): string
    {
        $carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'respaldo-'.Str::random(12);
        if (! @mkdir($carpeta, 0700, true)) {
            throw new RuntimeException('No se pudo crear una carpeta temporal.');
        }

        return $carpeta;
    }

    protected function borrarCarpeta(string $carpeta): void
    {
        if (! is_dir($carpeta)) {
            return;
        }

        $iterador = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($carpeta, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterador as $archivo) {
            $archivo->isDir() && ! $archivo->isLink() ? @rmdir($archivo->getPathname()) : @unlink($archivo->getPathname());
        }
        @rmdir($carpeta);
    }

    protected function versionServidor(): ?string
    {
        try {
            return (string) DB::selectOne('SELECT VERSION() AS v')->v;
        } catch (Throwable) {
            return null;
        }
    }

    protected function normalizar(string $ruta): string
    {
        return rtrim(str_replace('\\', '/', $ruta), '/');
    }

    protected function usuario(string $origen): ?string
    {
        return str_contains($origen, '@') ? $origen : null;
    }
}
