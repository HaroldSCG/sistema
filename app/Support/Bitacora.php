<?php

namespace App\Support;

use App\Enums\TipoBitacora;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use Throwable;
use WeakMap;

/**
 * Escribe Administración > Bitácora. Nunca lanza: si la base no responde,
 * la fila espera en storage/logs/bitacora-pendiente.jsonl y pasa a la
 * tabla con el siguiente registro que sí se guarde (o al abrir la página),
 * con su fecha y hora originales. Así quedan también las caídas de MySQL.
 */
final class Bitacora
{
    public const PENDIENTES = 'logs/bitacora-pendiente.jsonl';

    /** Una misma falla se registra una vez cada tantos minutos. */
    public const MINUTOS_REPETICION = 10;

    /** Líneas de la pila que se guardan con un error. */
    private const LINEAS_PILA = 15;

    /** @var array<string, mixed> se suma al comentario de lo que se registre dentro de conContexto() */
    private static array $contexto = [];

    private static bool $escribiendo = false;

    /** @var WeakMap<Throwable, true>|null fallas que ya tienen su propia fila (Neo4j, por ejemplo) */
    private static ?WeakMap $registradas = null;

    /**
     * @param  array<string, mixed>|string|null  $comentario  texto, o pares etiqueta => valor (los vacíos no se escriben)
     * @param  array<string, mixed>  $datos  identificadores para filtrar o enlazar
     * @param  string|null  $nivel  info, aviso o error; por defecto el del tipo
     * @param  string|null  $usuario  por defecto el correo del usuario con sesión ("Sistema" en consola)
     */
    public static function registrar(
        TipoBitacora $tipo,
        string $descripcion,
        array|string|null $comentario = null,
        array $datos = [],
        ?string $nivel = null,
        ?string $usuario = null,
    ): void {
        if (self::$escribiendo) {
            return;
        }

        self::$escribiendo = true;

        try {
            $fila = [
                'fecha' => now()->format('Y-m-d H:i:s'),
                'apartado' => $tipo->apartado()->value,
                'tipo' => $tipo->value,
                'nivel' => $nivel ?? $tipo->nivel(),
                'descripcion' => Str::limit($descripcion, 250),
                'comentario' => trim(self::texto($comentario ?? []).PHP_EOL.self::texto(self::$contexto)) ?: null,
                'datos' => $datos === [] ? null : json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'usuario' => $usuario ?? self::usuario(),
                'ip' => app()->runningInConsole() ? null : request()->ip(),
            ];

            try {
                DB::table('bitacora')->insert($fila);
            } catch (Throwable) {
                self::guardarPendiente($fila);

                return;
            }

            self::recuperarPendientes();
        } catch (Throwable $e) {
            Log::warning('Bitácora: no se pudo registrar un movimiento: '.$e->getMessage());
        } finally {
            self::$escribiendo = false;
        }
    }

    /**
     * Ejecuta $accion sumando $lineas al comentario de todo lo que registre
     * (por ejemplo, "Origen: Carga desde Excel").
     *
     * @template T
     *
     * @param  array<string, mixed>  $lineas
     * @param  Closure(): T  $accion
     * @return T
     */
    public static function conContexto(array $lineas, Closure $accion): mixed
    {
        $anterior = self::$contexto;
        self::$contexto = $lineas + $anterior;

        try {
            return $accion();
        } finally {
            self::$contexto = $anterior;
        }
    }

    /**
     * Una excepción que llegó al manejador de Laravel (un error 500, un
     * report() o un trabajo de la cola que falló). Cada falla distinta se
     * registra una vez cada MINUTOS_REPETICION minutos.
     */
    public static function excepcion(Throwable $e): void
    {
        try {
            for ($actual = $e; $actual; $actual = $actual->getPrevious()) {
                if (isset(self::$registradas[$actual])) {
                    return;
                }
            }

            if (! self::primeraVez(get_class($e).'|'.$e->getMessage().'|'.$e->getFile().'|'.$e->getLine())) {
                return;
            }

            [$tipo, $descripcion] = match (true) {
                self::esDeBaseDatos($e) => [TipoBitacora::ErrorBaseDatos, 'Falla de la base de datos: '.self::primeraLinea($e->getMessage())],
                str_contains(str_replace('\\', '/', $e->getFile()), '/Neo4j/') => [TipoBitacora::Neo4j, 'Falla de Neo4j: '.self::primeraLinea($e->getMessage())],
                default => [TipoBitacora::ErrorAplicacion, self::primeraLinea($e->getMessage()) ?: class_basename($e)],
            };

            self::registrar($tipo, $descripcion, self::detalleExcepcion($e), ['clase' => get_class($e)], nivel: 'error');
        } catch (Throwable) {
            // El manejador de Laravel ya deja la excepción en storage/logs.
        }
    }

    /** Marca una excepción que ya se registró con su propio tipo, para que el manejador no la repita. */
    public static function yaRegistrada(Throwable $e): void
    {
        self::$registradas ??= new WeakMap;
        self::$registradas[$e] = true;
    }

    /**
     * Si $firma no se registró en los últimos MINUTOS_REPETICION minutos.
     * Usa la caché en archivos: sirve aunque MySQL esté caído.
     */
    public static function primeraVez(string $firma): bool
    {
        try {
            return Cache::store('file')->add('bitacora.'.md5($firma), true, now()->addMinutes(self::MINUTOS_REPETICION));
        } catch (Throwable) {
            return true;
        }
    }

    /** Pasa a la tabla las filas que quedaron en espera mientras la base no respondía. */
    public static function recuperarPendientes(): void
    {
        $ruta = storage_path(self::PENDIENTES);

        if (! is_file($ruta)) {
            return;
        }

        $tomado = $ruta.'.'.getmypid();
        if (! @rename($ruta, $tomado)) {
            return;
        }

        $lineas = file($tomado, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $guardadas = 0;

        try {
            foreach ($lineas as $linea) {
                $fila = json_decode($linea, true);
                if (is_array($fila)) {
                    DB::table('bitacora')->insert($fila);
                }
                $guardadas++;
            }
        } catch (Throwable) {
            $resto = array_slice($lineas, $guardadas);
            @file_put_contents($ruta, implode(PHP_EOL, $resto).PHP_EOL, FILE_APPEND | LOCK_EX);
        } finally {
            @unlink($tomado);
        }
    }

    /**
     * Líneas "Campo: antes → después" de lo que cambió.
     *
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     * @param  array<string, string>  $etiquetas  campo => etiqueta; solo se comparan estos campos
     * @return list<string>
     */
    public static function cambios(array $antes, array $despues, array $etiquetas): array
    {
        $lineas = [];
        foreach ($etiquetas as $campo => $etiqueta) {
            $a = self::valor($antes[$campo] ?? null);
            $d = self::valor($despues[$campo] ?? null);

            if ($a !== $d) {
                $lineas[] = "{$etiqueta}: ".($a === '' ? '(vacío)' : $a).' → '.($d === '' ? '(vacío)' : $d);
            }
        }

        return $lineas;
    }

    /** @param  array<string, mixed>|string  $comentario */
    public static function texto(array|string $comentario): string
    {
        if (is_string($comentario)) {
            return trim($comentario);
        }

        $lineas = [];
        foreach ($comentario as $etiqueta => $valor) {
            if (is_array($valor)) {
                $valor = implode(PHP_EOL, array_map(fn ($v) => '  '.self::valor($v), array_filter($valor, fn ($v) => self::valor($v) !== '')));
                if ($valor !== '') {
                    $lineas[] = $etiqueta.':'.PHP_EOL.$valor;
                }

                continue;
            }

            $valor = self::valor($valor);
            if ($valor === '') {
                continue;
            }

            $lineas[] = is_int($etiqueta) ? $valor : (str_contains($valor, "\n") ? $etiqueta.':'.PHP_EOL.$valor : "{$etiqueta}: {$valor}");
        }

        return implode(PHP_EOL, $lineas);
    }

    private static function valor(mixed $valor): string
    {
        return match (true) {
            $valor === null => '',
            is_bool($valor) => $valor ? 'Sí' : 'No',
            $valor instanceof \DateTimeInterface => $valor->format('d/m/Y H:i'),
            is_array($valor) => implode(', ', array_map(fn ($v) => self::valor($v), $valor)),
            default => trim((string) $valor),
        };
    }

    private static function usuario(): ?string
    {
        try {
            $correo = User::actual()?->email;
        } catch (Throwable) {
            $correo = null;
        }

        return $correo ?? (app()->runningInConsole() ? 'Sistema' : null);
    }

    private static function guardarPendiente(array $fila): void
    {
        @file_put_contents(storage_path(self::PENDIENTES), json_encode($fila, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private static function esDeBaseDatos(Throwable $e): bool
    {
        for ($actual = $e; $actual; $actual = $actual->getPrevious()) {
            if ($actual instanceof QueryException || $actual instanceof PDOException) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function detalleExcepcion(Throwable $e): array
    {
        $pagina = null;
        if (! app()->runningInConsole()) {
            $peticion = request();
            // Las peticiones de Livewire llegan a /livewire/update: la página es la de origen.
            $pagina = str_contains($peticion->path(), 'livewire') && $peticion->headers->get('referer')
                ? $peticion->headers->get('referer').' (Livewire)'
                : $peticion->method().' '.$peticion->fullUrl();
        }

        // Primero los archivos de la app, que es donde se busca la causa; si no hay, la pila tal cual.
        $marcos = [];
        foreach ($e->getTrace() as $i => $marco) {
            if (isset($marco['file'])) {
                $marcos[$i] = $marco + ['ruta' => self::rutaRelativa($marco['file'])];
            }
        }
        $deLaApp = array_filter($marcos, fn (array $m) => ! str_starts_with($m['ruta'], 'vendor/'));

        $pila = [];
        foreach (array_slice($deLaApp ?: $marcos, 0, self::LINEAS_PILA, true) as $i => $marco) {
            $funcion = ($marco['class'] ?? '').($marco['type'] ?? '').($marco['function'] ?? '');
            $pila[] = "#{$i} {$marco['ruta']}:".($marco['line'] ?? '?')." {$funcion}()";
        }

        $lugar = self::rutaRelativa($e->getFile()).':'.$e->getLine();
        $primeroDeLaApp = reset($deLaApp);
        $causa = $e->getPrevious();

        return [
            'Mensaje' => Str::limit($e->getMessage(), 2000),
            'Tipo de error' => get_class($e),
            'Lugar' => $lugar,
            'Lugar en la app' => str_starts_with($lugar, 'vendor/') && $primeroDeLaApp ? $primeroDeLaApp['ruta'].':'.($primeroDeLaApp['line'] ?? '?') : null,
            'Página' => $pagina,
            'Comando' => app()->runningInConsole() ? implode(' ', array_slice($_SERVER['argv'] ?? [], 1)) : null,
            'Causa' => $causa ? get_class($causa).': '.Str::limit($causa->getMessage(), 500) : null,
            ($deLaApp ? 'Pila (archivos de la app)' : 'Pila') => implode(PHP_EOL, $pila),
        ];
    }

    private static function rutaRelativa(string $ruta): string
    {
        return Str::after(str_replace('\\', '/', $ruta), str_replace('\\', '/', base_path()).'/');
    }

    private static function primeraLinea(string $texto): string
    {
        return Str::limit(trim(strtok($texto, "\n") ?: ''), 200);
    }
}
