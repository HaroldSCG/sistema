-- ---------------------------------------------------------------------
-- 7.5 Vistas de consulta y métricas
--     Solo lectura. Las métricas de asistencia cuentan únicamente días
--     cerrados y sin feriado/suspensión: con las ausencias explícitas, el
--     número de registros ES el número de días con obligación de asistir.
--     Los días en que el estudiante estuvo suspendido (estado Suspendido) o
--     con permiso justificado (estado Justificado) tampoco cuentan.
-- ---------------------------------------------------------------------

-- Asignaciones con su estado calculado al día de hoy.
-- Cada script fija la intercalación y el modo de la sesión, así que se
-- pueden correr por separado (por ejemplo desde Workbench) y todo queda
-- igual. La base usa utf8mb4_unicode_ci como sus tablas y Laravel: los
-- procedimientos y triggers toman la intercalación de la base al crearse,
-- y con otra sus variables no se pueden comparar con las columnas
-- (error 1267, Illegal mix of collations).
-- Se puede volver a ejecutar en una base ya instalada: cada objeto se
-- borra (DROP ... IF EXISTS) y se vuelve a crear con su texto actual,
-- sin tocar datos. Así se actualiza la lógica de una base existente
-- (ver 9_actualizacion_suspensiones.sql).
ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET SESSION sql_mode =
    'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP VIEW IF EXISTS v_asignacion_docente;
CREATE VIEW v_asignacion_docente AS
SELECT a.ID_asignacion,
       a.ID_gradoseccion,
       gs.Anio,
       fn_texto_grado_seccion(a.ID_gradoseccion) AS Seccion,
       j.Nombre_jornada,
       a.ID_docente,
       CONCAT(d.Nombre, ' ', d.Apellido) AS Docente,
       d.ID_usuario,
       a.Fecha_inicio,
       a.Fecha_fin,
       COALESCE(a.Fecha_fin, fn_fin_anio(gs.Anio)) AS Fecha_fin_efectiva,
       fn_estado_asignacion(a.Fecha_inicio, a.Fecha_fin, gs.Anio, a.Estado, fn_hoy()) AS ID_estado_actual,
       ELT(fn_estado_asignacion(a.Fecha_inicio, a.Fecha_fin, gs.Anio, a.Estado, fn_hoy()),
           'Activa', 'Finalizada', 'Programada', 'Cancelada') AS Estado_actual,
       a.Motivo_cambio
  FROM Asignacion_docente a
  JOIN Grado_seccion gs ON gs.ID_gradoseccion = a.ID_gradoseccion
  JOIN Jornada j        ON j.ID_jornada = gs.ID_jornada
  JOIN Docente_guia d   ON d.ID_docente = a.ID_docente;

-- Historial con fin efectivo y bandera de vigencia hoy.
DROP VIEW IF EXISTS v_historial_estudiante;
CREATE VIEW v_historial_estudiante AS
SELECT h.ID_historial,
       h.ID_estudiante,
       h.Codigo_personal,
       h.Nombre_completo,
       h.ID_gradoseccion,
       gs.Anio,
       gs.ID_jornada,
       h.Grado_seccion_texto,
       h.Nombre_jornada,
       h.Fecha_inicio,
       h.Fecha_fin,
       COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio)) AS Fecha_fin_efectiva,
       (fn_hoy() BETWEEN h.Fecha_inicio AND COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio))) AS Vigente,
       h.Tipo_ingreso,
       h.Tipo_salida,
       h.Motivo_salida
  FROM Historial_estudiante h
  JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion;

-- Detalle de asistencia con todo su contexto (sección, jornada, bimestre).
-- Sin subconsultas en el SELECT: así MySQL la fusiona con cada consulta
-- (MERGE) en vez de materializar toda la tabla Asistencia.
DROP VIEW IF EXISTS v_asistencia_detalle;
CREATE VIEW v_asistencia_detalle AS
SELECT a.ID_asistencia,
       a.Fecha,
       a.Hora,
       a.ID_estado,
       ea.Nombre_estado,
       a.Metodo_registro,
       a.ID_estudiante,
       h.Codigo_personal,
       h.Nombre_completo,
       a.ID_historial,
       gs.ID_gradoseccion,
       gs.Anio,
       gs.ID_nivel,
       n.Nombre_nivel,
       gs.Grado,
       gs.Seccion,
       gs.ID_carrera,
       gs.ID_jornada,
       j.Nombre_jornada,
       pj.ID_periodo,
       p.Unidad AS Bimestre,
       (dnl.ID_dia_no_laborable IS NOT NULL) AS Dia_suspendido,
       (c.ID_cierre IS NOT NULL) AS Dia_cerrado,
       (ji.ID_justificacion IS NOT NULL) AS Justificada,
       -- Un día Suspendido (4) o Justificado (5) se muestra pero no cuenta.
       (dnl.ID_dia_no_laborable IS NULL AND c.ID_cierre IS NOT NULL AND a.ID_estado NOT IN (4, 5)) AS Cuenta_en_metricas
  FROM Asistencia a
  JOIN Estado_asistencia ea    ON ea.ID_estado = a.ID_estado
  JOIN Historial_estudiante h  ON h.ID_historial = a.ID_historial
  JOIN Grado_seccion gs        ON gs.ID_gradoseccion = h.ID_gradoseccion
  JOIN Nivel_academico n       ON n.ID_nivel = gs.ID_nivel
  JOIN Jornada j               ON j.ID_jornada = gs.ID_jornada
  LEFT JOIN Periodo_jornada pj ON pj.ID_jornada = gs.ID_jornada
                              AND a.Fecha BETWEEN pj.Fecha_inicio AND pj.Fecha_fin
  LEFT JOIN Periodo_acad p     ON p.ID_periodo = pj.ID_periodo
  LEFT JOIN Dia_no_laborable_jornada dnl ON dnl.ID_jornada = gs.ID_jornada
                                        AND dnl.Fecha = a.Fecha AND dnl.Estado = 1
  LEFT JOIN Cierre_asistencia c ON c.ID_jornada = gs.ID_jornada AND c.Fecha = a.Fecha
  -- Activa_key es única: a lo sumo una justificación aprobada por asistencia,
  -- así que el LEFT JOIN no duplica filas.
  LEFT JOIN Justificacion_inasistencia ji ON ji.Activa_key = a.ID_asistencia
                                         AND ji.Estado_justificacion = 2;

-- Métricas por estudiante y bimestre.
DROP VIEW IF EXISTS v_metricas_asistencia_estudiante;
CREATE VIEW v_metricas_asistencia_estudiante AS
SELECT ID_estudiante,
       MAX(Codigo_personal) AS Codigo_personal,
       MAX(Nombre_completo) AS Nombre_completo,
       Anio,
       ID_periodo,
       Bimestre,
       COUNT(*) AS Dias_obligatorios,
       SUM(ID_estado = 1) AS Presentes,
       SUM(ID_estado = 2) AS Tardes,
       SUM(ID_estado = 3) AS Ausentes,
       -- Una justificación aprobada convierte la asistencia en Presente:
       -- este número ya está incluido en Presentes.
       SUM(ID_estado = 1 AND Justificada) AS Presentes_por_justificacion,
       ROUND(100 * SUM(ID_estado IN (1, 2)) / COUNT(*), 2) AS Porcentaje_asistencia,
       ROUND(100 * SUM(ID_estado = 2) / COUNT(*), 2) AS Porcentaje_tardanza
  FROM v_asistencia_detalle
 WHERE Cuenta_en_metricas = 1
 GROUP BY ID_estudiante, Anio, ID_periodo, Bimestre;

-- Métricas por sección y bimestre.
DROP VIEW IF EXISTS v_metricas_asistencia_seccion;
CREATE VIEW v_metricas_asistencia_seccion AS
SELECT ID_gradoseccion,
       Anio,
       ID_nivel,
       Grado,
       Seccion,
       ID_jornada,
       ID_periodo,
       Bimestre,
       COUNT(DISTINCT ID_estudiante) AS Estudiantes,
       COUNT(*) AS Registros_obligatorios,
       SUM(ID_estado = 1) AS Presentes,
       SUM(ID_estado = 2) AS Tardes,
       SUM(ID_estado = 3) AS Ausentes,
       ROUND(100 * SUM(ID_estado IN (1, 2)) / COUNT(*), 2) AS Porcentaje_asistencia,
       ROUND(100 * SUM(ID_estado = 2) / COUNT(*), 2) AS Porcentaje_tardanza
  FROM v_asistencia_detalle
 WHERE Cuenta_en_metricas = 1
 GROUP BY ID_gradoseccion, Anio, ID_nivel, Grado, Seccion, ID_jornada, ID_periodo, Bimestre;

-- Métricas por grado (todas sus secciones) y bimestre.
DROP VIEW IF EXISTS v_metricas_asistencia_grado;
CREATE VIEW v_metricas_asistencia_grado AS
SELECT Anio,
       ID_nivel,
       Nombre_nivel,
       Grado,
       ID_carrera,
       ID_periodo,
       Bimestre,
       COUNT(DISTINCT ID_estudiante) AS Estudiantes,
       COUNT(*) AS Registros_obligatorios,
       SUM(ID_estado = 1) AS Presentes,
       SUM(ID_estado = 2) AS Tardes,
       SUM(ID_estado = 3) AS Ausentes,
       ROUND(100 * SUM(ID_estado IN (1, 2)) / COUNT(*), 2) AS Porcentaje_asistencia,
       ROUND(100 * SUM(ID_estado = 2) / COUNT(*), 2) AS Porcentaje_tardanza
  FROM v_asistencia_detalle
 WHERE Cuenta_en_metricas = 1
 GROUP BY Anio, ID_nivel, Nombre_nivel, Grado, ID_carrera, ID_periodo, Bimestre;

-- Métricas por jornada y bimestre.
DROP VIEW IF EXISTS v_metricas_asistencia_jornada;
CREATE VIEW v_metricas_asistencia_jornada AS
SELECT ID_jornada,
       Nombre_jornada,
       Anio,
       ID_periodo,
       Bimestre,
       COUNT(DISTINCT ID_estudiante) AS Estudiantes,
       COUNT(DISTINCT Fecha) AS Dias_lectivos,
       COUNT(*) AS Registros_obligatorios,
       SUM(ID_estado = 1) AS Presentes,
       SUM(ID_estado = 2) AS Tardes,
       SUM(ID_estado = 3) AS Ausentes,
       ROUND(100 * SUM(ID_estado IN (1, 2)) / COUNT(*), 2) AS Porcentaje_asistencia,
       ROUND(100 * SUM(ID_estado = 2) / COUNT(*), 2) AS Porcentaje_tardanza
  FROM v_asistencia_detalle
 WHERE Cuenta_en_metricas = 1
 GROUP BY ID_jornada, Nombre_jornada, Anio, ID_periodo, Bimestre;

-- Resultado actitudinal por estudiante y bimestre.
DROP VIEW IF EXISTS v_resumen_actitudinal;
CREATE VIEW v_resumen_actitudinal AS
SELECT a.ID_actitudinal,
       a.ID_estudiante,
       e.Codigo_personal,
       CONCAT(e.Nombre, ' ', e.Apellido) AS Estudiante,
       p.Anio,
       p.Unidad AS Bimestre,
       a.ID_periodo,
       10.00 AS Punteo_inicial,
       a.Punteo_actual AS Punteo_final,
       COALESCE(SUM(CASE WHEN b.Tipo_movimiento = 'SUMA'  THEN b.Puntos END), 0) AS Total_sumado,
       COALESCE(SUM(CASE WHEN b.Tipo_movimiento = 'RESTA' THEN b.Puntos END), 0) AS Total_restado,
       COUNT(b.ID_bitacora) AS Incidencias_aplicadas,
       COALESCE(SUM(c.Nivel_severidad = 'GRAVE'), 0) AS Graves,
       COALESCE(SUM(c.Nivel_severidad = 'MODERADA'), 0) AS Moderadas,
       COALESCE(SUM(c.Nivel_severidad = 'MENOR'), 0) AS Menores,
       COALESCE(SUM(c.Nivel_severidad = 'RECONOCIMIENTO'), 0) AS Reconocimientos
  FROM Actitudinal_est a
  JOIN Estudiante e   ON e.ID_estudiante = a.ID_estudiante
  JOIN Periodo_acad p ON p.ID_periodo = a.ID_periodo
  LEFT JOIN Bitacora_actitudinal b  ON b.ID_actitudinal = a.ID_actitudinal
  LEFT JOIN Solicitud_actitudinal s ON s.ID_solicitud = b.ID_solicitud
  LEFT JOIN Categoria_incidencia_actitudinal c ON c.ID_categoria = s.ID_categoria
 GROUP BY a.ID_actitudinal, a.ID_estudiante, e.Codigo_personal, e.Nombre, e.Apellido,
          p.Anio, p.Unidad, a.ID_periodo, a.Punteo_actual;

-- Resultado actitudinal anual (promedio de los bimestres registrados).
DROP VIEW IF EXISTS v_resumen_actitudinal_anual;
CREATE VIEW v_resumen_actitudinal_anual AS
SELECT ID_estudiante,
       Codigo_personal,
       Estudiante,
       Anio,
       COUNT(*) AS Bimestres,
       ROUND(AVG(Punteo_final), 2) AS Promedio_punteo,
       SUM(Total_sumado) AS Total_sumado,
       SUM(Total_restado) AS Total_restado,
       SUM(Incidencias_aplicadas) AS Incidencias_aplicadas,
       SUM(Graves) AS Graves,
       SUM(Moderadas) AS Moderadas,
       SUM(Menores) AS Menores,
       SUM(Reconocimientos) AS Reconocimientos
  FROM v_resumen_actitudinal
 GROUP BY ID_estudiante, Codigo_personal, Estudiante, Anio;


-- Suspensiones con el estudiante, su sección y jornada al registrarla, el
-- bimestre, los días lectivos que abarca y su estado al día de hoy:
-- Programada, En curso, Terminada o Anulada.
DROP VIEW IF EXISTS v_suspension_estudiante;
CREATE VIEW v_suspension_estudiante AS
SELECT s.ID_suspension,
       s.ID_estudiante,
       e.Codigo_personal,
       CONCAT(e.Nombre, ' ', e.Apellido) AS Nombre_completo,
       e.Nombre,
       e.Apellido,
       s.ID_historial,
       h.ID_gradoseccion,
       h.Grado_seccion_texto,
       gs.ID_jornada,
       h.Nombre_jornada,
       gs.ID_nivel,
       gs.Grado,
       gs.ID_carrera,
       s.ID_periodo,
       p.Anio,
       p.Unidad AS Bimestre,
       s.ID_solicitud,
       s.Tipo,
       s.Motivo,
       c.Nombre_categoria AS Categoria_incidencia,
       c.Nivel_severidad,
       s.Fecha_inicio,
       s.Fecha_fin,
       s.Fecha_fin_original,
       fn_dias_lectivos_rango(gs.ID_jornada, s.Fecha_inicio, s.Fecha_fin) AS Dias_lectivos,
       s.Comentario,
       s.Estado,
       CASE WHEN s.Estado = 2 THEN 'Anulada'
            WHEN fn_hoy() < s.Fecha_inicio THEN 'Programada'
            WHEN fn_hoy() <= s.Fecha_fin THEN 'En curso'
            ELSE 'Terminada' END AS Estado_actual,
       (s.Estado = 1 AND s.Fecha_fin < s.Fecha_fin_original) AS Levantada,
       s.Usuario_registro,
       s.Fecha_registro,
       s.Motivo_levantamiento,
       s.Usuario_levantamiento,
       s.Fecha_levantamiento
  FROM Suspension_estudiante s
  JOIN Estudiante e             ON e.ID_estudiante = s.ID_estudiante
  JOIN Historial_estudiante h   ON h.ID_historial = s.ID_historial
  JOIN Grado_seccion gs         ON gs.ID_gradoseccion = h.ID_gradoseccion
  JOIN Periodo_acad p           ON p.ID_periodo = s.ID_periodo
  LEFT JOIN Solicitud_actitudinal sa ON sa.ID_solicitud = s.ID_solicitud
  LEFT JOIN Categoria_incidencia_actitudinal c ON c.ID_categoria = sa.ID_categoria;
