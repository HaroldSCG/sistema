-- =====================================================================
-- asistencia_qr · Exportación hacia Neo4j
-- MySQL 8.0.45 · Script ADITIVO sobre asistencia_qr v2
-- ---------------------------------------------------------------------
-- No borra ni modifica datos. Agrega:
--   1. Índices por Fecha_actualizacion para la extracción incremental.
--   2. Vistas v_neo4j_* que entregan cada entidad con el formato que
--      esperan las sentencias de carga de Neo4j (nombres camelCase).
-- Se puede ejecutar varias veces: los índices se crean solo si faltan y
-- las vistas usan CREATE OR REPLACE.
--
--     mysql -u root -p asistencia_qr < mysql_exportacion_neo4j.sql
--
-- Las vistas usan SQL SECURITY DEFINER (valor por defecto): el usuario de
-- sincronización solo necesita SELECT sobre las vistas, no sobre las tablas.
--
-- Columna fechaCambio: momento de la última modificación de la fila en
-- MySQL. El sincronizador pide solo filas con fechaCambio posterior a su
-- marca de agua (menos un margen de solape). Las vistas sin fechaCambio
-- son catálogos pequeños y se envían completos en cada ejecución.
-- =====================================================================

-- La base es la que se indica al ejecutarlo (como en los scripts 3 a 9),
-- así sirve aunque no se llame asistencia_qr.
ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;


-- =====================================================================
-- 1. ÍNDICES PARA EXTRACCIÓN INCREMENTAL
-- =====================================================================

DROP PROCEDURE IF EXISTS tmp_crear_indice;

DELIMITER $$
CREATE PROCEDURE tmp_crear_indice(IN p_tabla VARCHAR(64), IN p_indice VARCHAR(64), IN p_columnas VARCHAR(200))
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.statistics
                    WHERE table_schema = DATABASE()
                      AND table_name = p_tabla
                      AND index_name = p_indice) THEN
        SET @tmp_sql = CONCAT('CREATE INDEX ', p_indice, ' ON ', p_tabla, ' (', p_columnas, ')');
        PREPARE tmp_st FROM @tmp_sql;
        EXECUTE tmp_st;
        DEALLOCATE PREPARE tmp_st;
    END IF;
END$$
DELIMITER ;

CALL tmp_crear_indice('Asistencia',            'idx_asistencia_actualizacion',  'Fecha_actualizacion');
CALL tmp_crear_indice('Historial_estudiante',  'idx_historial_actualizacion',   'Fecha_actualizacion');
CALL tmp_crear_indice('Solicitud_actitudinal', 'idx_solicitud_actualizacion',   'Fecha_actualizacion');
CALL tmp_crear_indice('Actitudinal_est',       'idx_actitudinal_actualizacion', 'Fecha_actualizacion');
CALL tmp_crear_indice('Estudiante',            'idx_estudiante_actualizacion',  'Fecha_actualizacion');

DROP PROCEDURE tmp_crear_indice;


-- =====================================================================
-- 2. VISTAS DE EXPORTACIÓN
-- =====================================================================

-- ---------------------------------------------------------------------
-- 2.1 Catálogos (se envían completos)
-- ---------------------------------------------------------------------

CREATE OR REPLACE VIEW v_neo4j_anio AS
SELECT c.Anio AS anio
  FROM Ciclo_escolar c;

CREATE OR REPLACE VIEW v_neo4j_bimestre AS
SELECT p.ID_periodo AS idPeriodo,
       p.Anio       AS anio,
       p.Unidad     AS unidad
  FROM Periodo_acad p;

-- diasHabiles: días de la semana activos, "1,2,3,4,5" (1 = lunes).
CREATE OR REPLACE VIEW v_neo4j_jornada AS
SELECT j.ID_jornada       AS idJornada,
       j.Nombre_jornada   AS nombre,
       j.Hora_inicio      AS horaInicio,
       j.Hora_fin         AS horaFin,
       j.Tolerancia_min   AS toleranciaMin,
       j.Anticipacion_min AS anticipacionMin,
       (SELECT GROUP_CONCAT(jd.Dia_semana ORDER BY jd.Dia_semana)
          FROM Jornada_dia jd
         WHERE jd.ID_jornada = j.ID_jornada AND jd.Activo = 1) AS diasHabiles
  FROM Jornada j;

CREATE OR REPLACE VIEW v_neo4j_nivel AS
SELECT n.ID_nivel     AS idNivel,
       n.Codigo_nivel AS codigo,
       n.Nombre_nivel AS nombre
  FROM Nivel_academico n;

CREATE OR REPLACE VIEW v_neo4j_carrera AS
SELECT c.ID_carrera     AS idCarrera,
       c.Nombre_carrera AS nombre,
       c.Estado         AS estado
  FROM Carrera c;

-- clasificacion = Nivel_severidad; movimiento = SUMA | RESTA (derivado).
CREATE OR REPLACE VIEW v_neo4j_categoria AS
SELECT c.ID_categoria     AS idCategoria,
       c.Nombre_categoria AS nombre,
       c.Nivel_severidad  AS clasificacion,
       c.Tipo_movimiento  AS movimiento,
       c.Puntos_min       AS puntosMin,
       c.Puntos_max       AS puntosMax,
       c.Estado           AS estado
  FROM Categoria_incidencia_actitudinal c;


-- ---------------------------------------------------------------------
-- 2.2 Calendario por jornada
--     Una fila por jornada y fecha dentro de sus bimestres configurados.
--     tipo: LECTIVO | NO_HABIL | FERIADO | SUSPENSION (misma precedencia
--     que fn_motivo_dia_no_lectivo). cerrado = 1 si ya se ejecutó el
--     cierre de asistencia de ese día.
-- ---------------------------------------------------------------------

CREATE OR REPLACE VIEW v_neo4j_calendario AS
WITH RECURSIVE dias (ID_jornada, ID_periodo, Fecha, Fecha_fin) AS (
    SELECT pj.ID_jornada, pj.ID_periodo, pj.Fecha_inicio, pj.Fecha_fin
      FROM Periodo_jornada pj
     WHERE pj.Fecha_inicio IS NOT NULL
    UNION ALL
    SELECT d.ID_jornada, d.ID_periodo, d.Fecha + INTERVAL 1 DAY, d.Fecha_fin
      FROM dias d
     WHERE d.Fecha < d.Fecha_fin
)
SELECT CONCAT(d.ID_jornada, '|', d.Fecha) AS clave,
       d.ID_jornada                       AS idJornada,
       d.ID_periodo                       AS idPeriodo,
       d.Fecha                            AS fecha,
       YEAR(d.Fecha)                      AS anio,
       CASE WHEN jd.ID_jornada_dia IS NULL THEN 'NO_HABIL'
            WHEN dnl.ID_dia_no_laborable IS NOT NULL THEN dnl.Tipo
            ELSE 'LECTIVO' END            AS tipo,
       CASE WHEN jd.ID_jornada_dia IS NULL THEN NULL
            ELSE dnl.Motivo END           AS motivo,
       (c.ID_cierre IS NOT NULL)          AS cerrado
  FROM dias d
  LEFT JOIN Jornada_dia jd
         ON jd.ID_jornada = d.ID_jornada
        AND jd.Dia_semana = WEEKDAY(d.Fecha) + 1
        AND jd.Activo = 1
  LEFT JOIN Dia_no_laborable_jornada dnl
         ON dnl.ID_jornada = d.ID_jornada
        AND dnl.Fecha = d.Fecha
        AND dnl.Estado = 1
  LEFT JOIN Cierre_asistencia c
         ON c.ID_jornada = d.ID_jornada
        AND c.Fecha = d.Fecha;


-- ---------------------------------------------------------------------
-- 2.3 Estructura académica y personas (incrementales)
-- ---------------------------------------------------------------------

-- claveGrado identifica el grado sin año ni jornada (PRI-1 = 1ro Primaria).
-- Diversificado se muestra como 4to, 5to y 6to.
CREATE OR REPLACE VIEW v_neo4j_seccion AS
SELECT gs.ID_gradoseccion                    AS idGradoSeccion,
       gs.Anio                               AS anio,
       gs.ID_nivel                           AS idNivel,
       n.Codigo_nivel                        AS codigoNivel,
       gs.Grado                              AS numeroGrado,
       CONCAT(n.Codigo_nivel, '-', gs.Grado) AS claveGrado,
       CASE n.Codigo_nivel
            WHEN 'PRE' THEN CONCAT('Preprimaria - ', ELT(gs.Grado, 'Prekinder', 'Kinder', 'Preparatoria'))
            WHEN 'DIV' THEN CONCAT(fn_ordinal(gs.Grado + 3), ' ', n.Nombre_nivel)
            ELSE CONCAT(fn_ordinal(gs.Grado), ' ', n.Nombre_nivel)
       END                                   AS nombreGrado,
       gs.Seccion                            AS letra,
       gs.ID_jornada                         AS idJornada,
       gs.ID_carrera                         AS idCarrera,
       CONCAT(fn_texto_grado_seccion(gs.ID_gradoseccion), ' · ', j.Nombre_jornada) AS nombre,
       gs.Fecha_actualizacion                AS fechaCambio
  FROM Grado_seccion gs
  JOIN Nivel_academico n ON n.ID_nivel = gs.ID_nivel
  JOIN Jornada j         ON j.ID_jornada = gs.ID_jornada;

CREATE OR REPLACE VIEW v_neo4j_estudiante AS
SELECT e.ID_estudiante       AS idEstudiante,
       e.Codigo_personal     AS codigoPersonal,
       e.Nombre              AS nombre,
       e.Apellido            AS apellido,
       e.Estado              AS estado,
       e.Fecha_actualizacion AS fechaCambio
  FROM Estudiante e;

-- fechaFinEfectiva: Fecha_fin o el 31/12 del año de la sección.
CREATE OR REPLACE VIEW v_neo4j_inscripcion AS
SELECT h.ID_historial                              AS idHistorial,
       h.ID_estudiante                             AS idEstudiante,
       h.ID_gradoseccion                           AS idGradoSeccion,
       h.Fecha_inicio                              AS fechaInicio,
       h.Fecha_fin                                 AS fechaFin,
       COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio)) AS fechaFinEfectiva,
       h.Tipo_ingreso                              AS tipoIngreso,
       h.Tipo_salida                               AS tipoSalida,
       h.Fecha_actualizacion                       AS fechaCambio
  FROM Historial_estudiante h
  JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion;


-- ---------------------------------------------------------------------
-- 2.4 Eventos (incrementales)
-- ---------------------------------------------------------------------

-- clave = idEstudiante|fecha (clave natural: un registro por estudiante y día).
-- claveDia = idJornada|fecha: el día del calendario de su jornada.
CREATE OR REPLACE VIEW v_neo4j_asistencia AS
SELECT a.ID_asistencia                        AS idAsistencia,
       a.ID_estudiante                        AS idEstudiante,
       a.ID_historial                         AS idHistorial,
       CONCAT(a.ID_estudiante, '|', a.Fecha)  AS clave,
       CONCAT(gs.ID_jornada, '|', a.Fecha)    AS claveDia,
       a.Fecha                                AS fecha,
       a.Hora                                 AS hora,
       UPPER(ea.Nombre_estado)                AS estado,
       UPPER(a.Metodo_registro)               AS metodo,
       (a.Usuario_correccion IS NOT NULL)     AS corregida,
       a.Fecha_actualizacion                  AS fechaCambio
  FROM Asistencia a
  JOIN Estado_asistencia ea   ON ea.ID_estado = a.ID_estado
  JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
  JOIN Grado_seccion gs       ON gs.ID_gradoseccion = h.ID_gradoseccion;

-- Una fila por asistencia con justificaciones; justificada = 1 si alguna
-- está aprobada.
CREATE OR REPLACE VIEW v_neo4j_justificacion AS
SELECT ji.ID_asistencia                  AS idAsistencia,
       MAX(ji.Estado_justificacion = 2)  AS justificada,
       MAX(ji.Fecha_actualizacion)       AS fechaCambio
  FROM Justificacion_inasistencia ji
 GROUP BY ji.ID_asistencia;

CREATE OR REPLACE VIEW v_neo4j_actitudinal AS
SELECT ae.ID_actitudinal                         AS idActitudinal,
       ae.ID_estudiante                          AS idEstudiante,
       ae.ID_periodo                             AS idPeriodo,
       CONCAT(ae.ID_estudiante, '|', ae.ID_periodo) AS clave,
       ae.Punteo_actual                          AS punteoActual,
       ae.Fecha_actualizacion                    AS fechaCambio
  FROM Actitudinal_est ae;

-- Solicitudes de incidencia con su resolución y, si fue aprobada, el
-- movimiento aplicado (bitácora). No se exporta la descripción: Neo4j
-- solo guarda lo que necesitan las métricas.
CREATE OR REPLACE VIEW v_neo4j_incidencia AS
SELECT s.ID_solicitud                                AS idSolicitud,
       s.ID_estudiante                               AS idEstudiante,
       s.ID_historial                                AS idHistorial,
       s.ID_periodo                                  AS idPeriodo,
       s.ID_categoria                                AS idCategoria,
       CONCAT(s.ID_estudiante, '|', s.ID_periodo)    AS claveActitudinal,
       CONCAT(gs.ID_jornada, '|', s.Fecha_incidencia) AS claveDia,
       s.Fecha_incidencia                            AS fecha,
       s.Puntos                                      AS puntos,
       CASE s.Estado_solicitud WHEN 1 THEN 'PENDIENTE'
                               WHEN 2 THEN 'APROBADA'
                               ELSE 'RECHAZADA' END  AS estado,
       COALESCE(b.Tipo_movimiento, c.Tipo_movimiento) AS movimiento,   -- el aplicado, si ya se aprobó
       c.Nivel_severidad                             AS clasificacion,
       DATE_FORMAT(s.Fecha_solicitud,  '%Y-%m-%dT%H:%i:%s') AS fechaSolicitud,
       DATE_FORMAT(s.Fecha_resolucion, '%Y-%m-%dT%H:%i:%s') AS fechaResolucion,
       b.Punteo_anterior                             AS punteoAnterior,
       b.Punteo_nuevo                                AS punteoNuevo,
       DATE_FORMAT(b.Fecha_movimiento, '%Y-%m-%dT%H:%i:%s') AS fechaAplicacion,
       s.Fecha_actualizacion                         AS fechaCambio
  FROM Solicitud_actitudinal s
  JOIN Categoria_incidencia_actitudinal c ON c.ID_categoria = s.ID_categoria
  JOIN Historial_estudiante h            ON h.ID_historial = s.ID_historial
  JOIN Grado_seccion gs                  ON gs.ID_gradoseccion = h.ID_gradoseccion
  LEFT JOIN Bitacora_actitudinal b       ON b.ID_solicitud = s.ID_solicitud;


-- Suspensiones de estudiantes (todas, también las anuladas). diasLectivos
-- son los días lectivos que abarca con su fecha de fin actual.
CREATE OR REPLACE VIEW v_neo4j_suspension AS
SELECT s.ID_suspension                               AS idSuspension,
       s.ID_estudiante                               AS idEstudiante,
       s.ID_historial                                AS idHistorial,
       s.ID_periodo                                  AS idPeriodo,
       s.ID_solicitud                                AS idSolicitud,
       UPPER(s.Tipo)                                 AS tipo,
       s.Motivo                                      AS motivo,
       s.Fecha_inicio                                AS fechaInicio,
       s.Fecha_fin                                   AS fechaFin,
       s.Fecha_fin_original                          AS fechaFinOriginal,
       fn_dias_lectivos_rango(gs.ID_jornada, s.Fecha_inicio, s.Fecha_fin) AS diasLectivos,
       CASE s.Estado WHEN 1 THEN 'VIGENTE' ELSE 'ANULADA' END AS estado,
       (s.Estado = 1 AND s.Fecha_fin < s.Fecha_fin_original) AS levantada,
       DATE_FORMAT(s.Fecha_registro, '%Y-%m-%dT%H:%i:%s') AS fechaRegistro,
       s.Fecha_actualizacion                         AS fechaCambio
  FROM Suspension_estudiante s
  JOIN Historial_estudiante h ON h.ID_historial = s.ID_historial
  JOIN Grado_seccion gs       ON gs.ID_gradoseccion = h.ID_gradoseccion;

-- =====================================================================
-- 3. VERIFICACIÓN
-- =====================================================================
SELECT 'v_neo4j_calendario'  AS vista, COUNT(*) AS filas FROM v_neo4j_calendario
UNION ALL SELECT 'v_neo4j_seccion',     COUNT(*) FROM v_neo4j_seccion
UNION ALL SELECT 'v_neo4j_inscripcion', COUNT(*) FROM v_neo4j_inscripcion
UNION ALL SELECT 'v_neo4j_asistencia',  COUNT(*) FROM v_neo4j_asistencia
UNION ALL SELECT 'v_neo4j_incidencia',  COUNT(*) FROM v_neo4j_incidencia
UNION ALL SELECT 'v_neo4j_suspension',  COUNT(*) FROM v_neo4j_suspension;
