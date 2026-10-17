# asistencia_qr · Neo4j

Réplica analítica en Neo4j de la base MySQL `asistencia_qr` (v2). MySQL sigue
siendo la fuente de verdad: Neo4j se llena solo con el sincronizador y se puede
reconstruir desde cero en cualquier momento.

## Requisitos

- MySQL 8.0 con `asistencia_qr` v2 instalada.
- Neo4j 5.26 LTS o 2025.x, Community o Enterprise, sin APOC ni GDS. El
  sincronizador usa la API HTTP (puerto 7474).
- PHP 8.3 con `ext-curl` y `ext-pdo_mysql`.

## Archivos

Las rutas de `database/` son relativas a esta carpeta; las de `app/`, a la
raíz del proyecto.

| Archivo | Para qué |
|---|---|
| `database/mysql/mysql_exportacion_neo4j.sql` | Vistas `v_neo4j_*` e índices para la extracción. Aditivo: no cambia datos. |
| `database/neo4j/neo4j_esquema.cypher` | Restricciones, índices y catálogos fijos de Neo4j. La app lo instala sola en la primera sincronización y en cada completa. |
| `database/neo4j/neo4j_sincronizacion.cypher` | Sentencias de carga que ejecuta el sincronizador (no se ejecutan a mano). |
| `database/neo4j/neo4j_metricas.cypher` | 20 consultas de métricas, patrones y calidad de datos, con parámetro `$p`. Las usan los tableros de Analítica. |
| `database/neo4j/neo4j_graficas.cypher` | Consultas de las gráficas: las del panel diario (varias jornadas y bimestres a la vez) y la de asistencia por día de la semana de Analítica. |
| `database/neo4j/pruebas_neo4j.cypher` | Prueba de punta a punta (150 comprobaciones) para una instancia vacía. |
| `app/Neo4j/Neo4jHttp.php` | Cliente mínimo de la API HTTP transaccional de Neo4j. |
| `app/Neo4j/SincronizadorNeo4j.php` | Sincronizador MySQL → Neo4j (incremental y completo). |
| `app/Services/SincronizacionNeo4jService.php` | Corre el sincronizador, instala el esquema y guarda cómo terminó la última sincronización. |
| `app/Console/Commands/SincronizarNeo4j.php` | Comando `php artisan neo4j:sincronizar [--completo]`. |
| `app/Filament/Pages/SincronizacionNeo4j.php` | Administración > Sincronización Neo4j: estado, marcas de agua y botones para sincronizar. |
| `app/Filament/Pages/Analitica/` | Los 7 tableros del menú Analítica (asistencia, incidencias, punteo, alertas, asistencia y conducta, similitud y calidad de datos). |

## Instalación

1. MySQL, una vez:
   `mysql -u root -p asistencia_qr < database/bd/neo4j/database/mysql/mysql_exportacion_neo4j.sql`
2. `.env` del servidor: `NEO4J_URL` (API HTTP, por ejemplo `http://127.0.0.1:7474`),
   `NEO4J_USUARIO`, `NEO4J_CLAVE` y `NEO4J_BASE`. La conexión ya está en
   `config/services.php`.
3. Primera carga: `php artisan neo4j:sincronizar --completo`, o el botón
   Sincronización completa en Administración > Sincronización Neo4j. Instala
   el esquema de Neo4j si falta.
4. Programación: ya está en `routes/console.php` (incremental cada 5 minutos,
   completa a las 02:30). Solo hace falta el cron de Laravel en el servidor:
   `* * * * * cd /ruta/al/sistema && php artisan schedule:run >> /dev/null 2>&1`
5. Zona horaria: MySQL debe trabajar en `-06:00` (`default-time-zone='-06:00'`
   en `my.cnf`). Si los eventos de MySQL guardan la hora en UTC, la página
   Mantenimiento lo avisa; el sincronizador no adelanta su marca de agua más
   allá de la hora de MySQL, así que no se pierden cambios, pero las fechas de
   actualización quedan corridas.

6. Tiempo real (panel diario): cada registro en MySQL avisa por WebSocket
   (Laravel Reverb) y encola una sincronización incremental; al terminar,
   otro aviso redibuja las gráficas. Hace falta `BROADCAST_CONNECTION=reverb`
   con las variables `REVERB_*` de `.env.example`, el servidor
   `php artisan reverb:start` y un trabajador de la cola
   (`php artisan queue:work`); `composer dev` levanta los dos. Sin Reverb el
   panel se actualiza cada minuto y las gráficas con la sincronización
   programada.

Quién entra: los tableros de Analítica, Superadmin, Administrador y Dirección;
la página de sincronización, Superadmin y Administrador.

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
$filas = app(\App\Services\AnaliticaService::class)->consultar('asistencia_metricas', [
    'anio' => 2026, 'nivel' => 'SECCION', 'agrupacion' => 'BIMESTRE',
]);
```

Las claves de `$p` están descritas al inicio del archivo y en cada consulta.
`$p` debe llegar a Neo4j como mapa: `AnaliticaService::consultar()` ya envía
`(object) []` cuando no hay claves (un arreglo vacío de PHP viaja como lista
JSON).
