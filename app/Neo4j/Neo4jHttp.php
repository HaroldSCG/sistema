<?php

declare(strict_types=1);

namespace App\Neo4j;

use RuntimeException;
use stdClass;

/**
 * Cliente mínimo para la API HTTP transaccional de Neo4j
 * (POST /db/{base}/tx ...). Solo usa la extensión curl de PHP.
 *
 * - consultar(): una sentencia en su propia transacción (lecturas, métricas).
 * - iniciar() / ejecutar() / confirmar() / revertir(): transacción explícita,
 *   para que el sincronizador pueda validar el resultado antes de confirmar.
 *
 * Cualquier error de Neo4j se lanza como RuntimeException; Neo4j revierte
 * por su cuenta la transacción en la que ocurrió el error.
 */
final class Neo4jHttp
{
    public function __construct(
        private readonly string $url,
        private readonly string $usuario,
        private readonly string $clave,
        private readonly string $baseDatos = 'neo4j',
        private readonly int $timeoutSegundos = 120,
    ) {}

    /**
     * Ejecuta una sentencia y confirma. Devuelve las filas como arreglos asociativos.
     *
     * @param  array<string, mixed>  $parametros
     * @return list<array<string, mixed>>
     */
    public function consultar(string $cypher, array $parametros = []): array
    {
        $respuesta = $this->http('POST', $this->ruta('/tx/commit'), [
            'statements' => [$this->sentencia($cypher, $parametros)],
        ]);

        return $this->filas($respuesta);
    }

    /** Abre una transacción y devuelve su identificador. */
    public function iniciar(): string
    {
        $respuesta = $this->http('POST', $this->ruta('/tx'), ['statements' => []]);
        $commit = (string) ($respuesta['commit'] ?? '');

        if (preg_match('~/tx/([^/]+)/commit$~', $commit, $m) !== 1) {
            throw new RuntimeException('Neo4j no devolvió el identificador de la transacción.');
        }

        return $m[1];
    }

    /**
     * Ejecuta una sentencia dentro de la transacción indicada.
     *
     * @param  array<string, mixed>  $parametros
     * @return list<array<string, mixed>>
     */
    public function ejecutar(string $transaccion, string $cypher, array $parametros = []): array
    {
        $respuesta = $this->http('POST', $this->ruta('/tx/'.rawurlencode($transaccion)), [
            'statements' => [$this->sentencia($cypher, $parametros)],
        ]);

        return $this->filas($respuesta);
    }

    public function confirmar(string $transaccion): void
    {
        $this->http('POST', $this->ruta('/tx/'.rawurlencode($transaccion).'/commit'), ['statements' => []]);
    }

    /** Revierte la transacción. No falla si Neo4j ya la había cerrado. */
    public function revertir(string $transaccion): void
    {
        try {
            $this->http('DELETE', $this->ruta('/tx/'.rawurlencode($transaccion)), null);
        } catch (RuntimeException) {
            // La transacción ya no existe (Neo4j la revierte sola ante un error).
        }
    }

    private function ruta(string $sufijo): string
    {
        return rtrim($this->url, '/').'/db/'.rawurlencode($this->baseDatos).$sufijo;
    }

    /**
     * @param  array<string, mixed>  $parametros
     * @return array<string, mixed>
     */
    private function sentencia(string $cypher, array $parametros): array
    {
        return [
            'statement' => $cypher,
            'parameters' => $parametros === [] ? new stdClass : $parametros,
            'resultDataContents' => ['row'],
        ];
    }

    /**
     * @param  array<string, mixed>  $respuesta
     * @return list<array<string, mixed>>
     */
    private function filas(array $respuesta): array
    {
        $resultado = $respuesta['results'][0] ?? null;
        if ($resultado === null) {
            return [];
        }

        $columnas = $resultado['columns'] ?? [];
        $filas = [];
        foreach ($resultado['data'] ?? [] as $dato) {
            $filas[] = array_combine($columnas, $dato['row']);
        }

        return $filas;
    }

    /**
     * @param  array<string, mixed>|null  $cuerpo
     * @return array<string, mixed>
     */
    private function http(string $metodo, string $url, ?array $cuerpo): array
    {
        $ch = curl_init($url);
        $opciones = [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSegundos,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERPWD => $this->usuario.':'.$this->clave,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json;charset=UTF-8'],
        ];
        if ($cuerpo !== null) {
            $opciones[CURLOPT_POSTFIELDS] = json_encode($cuerpo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($ch, $opciones);

        $texto = curl_exec($ch);
        if ($texto === false) {
            throw new RuntimeException('No se pudo conectar con Neo4j: '.curl_error($ch));
        }
        $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        $datos = $texto === '' ? [] : json_decode((string) $texto, true);
        if (! is_array($datos)) {
            throw new RuntimeException("Neo4j respondió HTTP {$codigo} con un cuerpo que no es JSON.");
        }
        if (! empty($datos['errors'])) {
            $error = $datos['errors'][0];
            throw new RuntimeException('Neo4j: '.($error['code'] ?? 'Error').': '.($error['message'] ?? ''));
        }
        if ($codigo >= 400) {
            throw new RuntimeException("Neo4j respondió HTTP {$codigo}.");
        }

        return $datos;
    }
}
