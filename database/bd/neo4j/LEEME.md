# asistencia_qr · Neo4j

Réplica analítica en Neo4j de la base MySQL `asistencia_qr` (v2). MySQL sigue
siendo la fuente de verdad: Neo4j se llena solo con el sincronizador y se puede
reconstruir desde cero en cualquier momento.

## Requisitos

- MySQL 8.0 con `asistencia_qr` v2 instalada.
- Neo4j 5.26 LTS o 2025.x, Community o Enterprise, sin APOC ni GDS. El
  sincronizador usa la API HTTP (puerto 7474).
- PHP 8.3 con `ext-curl` y `ext-pdo_mysql`; Laravel 11 o posterior para el comando.

## Archivos

| Archivo | Para qué |
|---|---|
| `database/mysql/mysql_exportacion_neo4j.sql` | Vistas `v_neo4j_*` e índices para la extracción. Aditivo: no cambia datos. |
| `database/neo4j/neo4j_esquema.cypher` | Restricciones, índices y catálogos fijos de Neo4j. |
| `database/neo4j/neo4j_sincronizacion.cypher` | Sentencias de carga que ejecuta el sincronizador (no se ejecutan a mano). |
| `database/neo4j/neo4j_metricas.cypher` | 20 consultas de métricas, patrones y calidad de datos, con parámetro `$p`. |
| `database/neo4j/pruebas_neo4j.cypher` | Prueba de punta a punta (143 comprobaciones) para una instancia vacía. |
| `app/Neo4j/Neo4jHttp.php` | Cliente mínimo de la API HTTP transaccional de Neo4j. |
| `app/Neo4j/SincronizadorNeo4j.php` | Sincronizador MySQL → Neo4j (incremental y completo). |
| `app/Console/Commands/SincronizarNeo4j.php` | Comando `php artisan neo4j:sincronizar [--completo]`. |

## Instalación

1. MySQL: `mysql -u root -p asistencia_qr < database/mysql/mysql_exportacion_neo4j.sql`
2. Neo4j: `cypher-shell -u neo4j -p <clave> -f database/neo4j/neo4j_esquema.cypher`
3. Laravel: copiar `app/` y `database/neo4j/`, y agregar en `config/services.php`:

   ```php
   'neo4j' => [
       'url'     => env('NEO4J_URL', 'http://localhost:7474'),
       'usuario' => env('NEO4J_USUARIO', 'neo4j'),
       'clave'   => env('NEO4J_CLAVE'),
       'base'    => env('NEO4J_BASE', 'neo4j'),
   ],
   ```

4. Primera carga: `php artisan neo4j:sincronizar --completo`
5. Programación en `routes/console.php`:

   ```php
   Schedule::command('neo4j:sincronizar')->everyFiveMinutes()->withoutOverlapping();
   Schedule::command('neo4j:sincronizar --completo')->dailyAt('02:30')->withoutOverlapping();
   ```

## Prueba en su Neo4j

En una instancia vacía, por ejemplo una base nueva de Neo4j Desktop o un
contenedor de prueba:

    cypher-shell -u neo4j -p <clave> -f database/neo4j/pruebas_neo4j.cypher

La última sentencia lista cada comprobación; la penúltima debe decir
`TODAS LAS PRUEBAS PASARON`. Si la base no está vacía, la primera sentencia
falla a propósito y no se modifica nada.

## Uso de las consultas

Cada bloque `// @consulta <nombre>` de `neo4j_metricas.cypher` recibe un solo
parámetro `$p` (mapa). Ejemplo desde Laravel:

```php
$sentencias = SincronizadorNeo4j::leerSentencias(base_path('database/neo4j/neo4j_metricas.cypher'));
$filas = $neo4j->consultar($sentencias['asistencia_metricas'], ['p' => [
    'anio' => 2026, 'nivel' => 'SECCION', 'agrupacion' => 'BIMESTRE',
]]);
```

Las claves de `$p` están descritas al inicio del archivo y en cada consulta.
`$p` debe llegar como mapa: si no hay claves, envíe `['p' => (object) []]`
(un arreglo vacío de PHP viaja como lista JSON).
