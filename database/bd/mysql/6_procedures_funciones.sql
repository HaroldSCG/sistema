-- =====================================================================
-- 6. PROCEDIMIENTOS Y FUNCIONES
-- =====================================================================
-- Patrón de todos los procedimientos públicos (sp_*):
--   1. Se niegan a ejecutarse dentro de una transacción ya abierta
--      (START TRANSACTION haría COMMIT implícito de la transacción externa).
--   2. Abren su propia transacción y bloquean (FOR UPDATE) la fila padre
--      para serializar operaciones concurrentes sobre el mismo registro.
--   3. Activan @asistencia_qr_contexto, la marca que los triggers de las
--      tablas protegidas exigen para aceptar escrituras.
--   4. Ante CUALQUIER error: ROLLBACK de lo que ellos iniciaron, limpian la
--      marca y relanzan el error original (RESIGNAL). Nunca queda una
--      transacción abierta ni un cambio parcial.
-- Los procedimientos privados (prv_*) asumen que ya están dentro de la
-- transacción de un procedimiento público y no la abren ni la cierran.
-- Los mensajes de error se recortan a 128 caracteres (límite de SIGNAL).
-- =====================================================================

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

DELIMITER $$

-- ---------------------------------------------------------------------
-- 6.1 Funciones de fecha, calendario y texto
-- ---------------------------------------------------------------------
-- Fecha y hora local del colegio. Guatemala es UTC-6 todo el año, así que
-- no hace falta cargar las tablas de zonas horarias del servidor.
DROP FUNCTION IF EXISTS fn_ahora$$
CREATE FUNCTION fn_ahora() RETURNS DATETIME
    NOT DETERMINISTIC NO SQL
BEGIN
    RETURN CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-06:00');
END$$

DROP FUNCTION IF EXISTS fn_hoy$$
CREATE FUNCTION fn_hoy() RETURNS DATE
    NOT DETERMINISTIC NO SQL
BEGIN
    RETURN DATE(fn_ahora());
END$$

DROP FUNCTION IF EXISTS fn_fin_anio$$
CREATE FUNCTION fn_fin_anio(p_anio INT) RETURNS DATE
    DETERMINISTIC NO SQL
BEGIN
    RETURN STR_TO_DATE(CONCAT(p_anio, '-12-31'), '%Y-%m-%d');
END$$

DROP FUNCTION IF EXISTS fn_ordinal$$
CREATE FUNCTION fn_ordinal(p_numero INT) RETURNS VARCHAR(5)
    DETERMINISTIC NO SQL
BEGIN
    RETURN ELT(p_numero, '1ro', '2do', '3ro', '4to', '5to', '6to');
END$$

-- Texto legible de una sección. Diversificado se muestra como 4to-6to.
-- Ej.: "1ro Primaria, Sección A (2026)",
--      "4to Diversificado - Perito Contador, Sección B (2026)".
DROP FUNCTION IF EXISTS fn_texto_grado_seccion$$
CREATE FUNCTION fn_texto_grado_seccion(p_id_gradoseccion INT) RETURNS VARCHAR(150)
    READS SQL DATA
BEGIN
    DECLARE v_codigo  VARCHAR(10);
    DECLARE v_nivel   VARCHAR(30);
    DECLARE v_grado   TINYINT;
    DECLARE v_seccion VARCHAR(5);
    DECLARE v_carrera VARCHAR(60);
    DECLARE v_anio    INT;
    DECLARE v_texto   VARCHAR(150);

    SELECT n.Codigo_nivel, n.Nombre_nivel, gs.Grado, gs.Seccion, c.Nombre_carrera, gs.Anio
      INTO v_codigo, v_nivel, v_grado, v_seccion, v_carrera, v_anio
      FROM Grado_seccion gs
      JOIN Nivel_academico n ON n.ID_nivel = gs.ID_nivel
      LEFT JOIN Carrera c ON c.ID_carrera = gs.ID_carrera
     WHERE gs.ID_gradoseccion = p_id_gradoseccion;

    IF v_codigo IS NULL THEN
        RETURN NULL;
    END IF;

    SET v_texto = CASE v_codigo
        WHEN 'PRE' THEN CONCAT(v_nivel, ' - ', ELT(v_grado, 'Prekinder', 'Kinder', 'Preparatoria'))
        WHEN 'DIV' THEN CONCAT(fn_ordinal(v_grado + 3), ' ', v_nivel, ' - ', COALESCE(v_carrera, ''))
        ELSE CONCAT(fn_ordinal(v_grado), ' ', v_nivel)
    END;

    RETURN LEFT(CONCAT(v_texto, ', Sección ', v_seccion, ' (', v_anio, ')'), 150);
END$$

-- Devuelve NULL si la fecha es día lectivo para la jornada; si no, el motivo.
-- Lectivo = día de semana activo + dentro de un bimestre configurado + sin
-- feriado ni suspensión vigente.
DROP FUNCTION IF EXISTS fn_motivo_dia_no_lectivo$$
CREATE FUNCTION fn_motivo_dia_no_lectivo(p_id_jornada INT, p_fecha DATE) RETURNS VARCHAR(120)
    READS SQL DATA
BEGIN
    DECLARE v_tipo   VARCHAR(10);
    DECLARE v_motivo VARCHAR(255);

    IF p_id_jornada IS NULL OR p_fecha IS NULL THEN
        RETURN 'jornada o fecha no indicada';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM Jornada_dia
                    WHERE ID_jornada = p_id_jornada
                      AND Dia_semana = WEEKDAY(p_fecha) + 1
                      AND Activo = 1) THEN
        RETURN 'no es día hábil de la jornada';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM Periodo_jornada
                    WHERE ID_jornada = p_id_jornada
                      AND p_fecha BETWEEN Fecha_inicio AND Fecha_fin) THEN
        RETURN 'está fuera de los bimestres configurados';
    END IF;

    SELECT Tipo, Motivo INTO v_tipo, v_motivo
      FROM Dia_no_laborable_jornada
     WHERE ID_jornada = p_id_jornada AND Fecha = p_fecha AND Estado = 1;

    IF v_tipo IS NOT NULL THEN
        RETURN LEFT(CONCAT(IF(v_tipo = 'FERIADO', 'feriado: ', 'suspensión: '), v_motivo), 120);
    END IF;

    RETURN NULL;
END$$

DROP FUNCTION IF EXISTS fn_es_dia_lectivo$$
CREATE FUNCTION fn_es_dia_lectivo(p_id_jornada INT, p_fecha DATE) RETURNS TINYINT
    READS SQL DATA
BEGIN
    RETURN IF(fn_motivo_dia_no_lectivo(p_id_jornada, p_fecha) IS NULL, 1, 0);
END$$

-- Bimestre (ID_periodo) que contiene la fecha en el calendario de la jornada.
DROP FUNCTION IF EXISTS fn_periodo_de_fecha$$
CREATE FUNCTION fn_periodo_de_fecha(p_id_jornada INT, p_fecha DATE) RETURNS INT
    READS SQL DATA
BEGIN
    DECLARE v_id INT DEFAULT NULL;

    SELECT ID_periodo INTO v_id
      FROM Periodo_jornada
     WHERE ID_jornada = p_id_jornada
       AND p_fecha BETWEEN Fecha_inicio AND Fecha_fin
     LIMIT 1;

    RETURN v_id;
END$$

-- Historial vigente del estudiante en la fecha (la sección debe ser del
-- mismo año que la fecha). NULL si no tiene.
DROP FUNCTION IF EXISTS fn_historial_en_fecha$$
CREATE FUNCTION fn_historial_en_fecha(p_id_estudiante INT, p_fecha DATE) RETURNS INT
    READS SQL DATA
BEGIN
    DECLARE v_id INT DEFAULT NULL;

    SELECT h.ID_historial INTO v_id
      FROM Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
     WHERE h.ID_estudiante = p_id_estudiante
       AND gs.Anio = YEAR(p_fecha)
       AND h.Fecha_inicio <= p_fecha
       AND (h.Fecha_fin IS NULL OR h.Fecha_fin >= p_fecha)
     ORDER BY h.Fecha_inicio DESC
     LIMIT 1;

    RETURN v_id;
END$$

-- Suspensión vigente (Estado = 1) del estudiante que cubre la fecha, o
-- NULL. Una levantada antes de tiempo ya tiene Fecha_fin adelantada.
DROP FUNCTION IF EXISTS fn_suspension_en_fecha$$
CREATE FUNCTION fn_suspension_en_fecha(p_id_estudiante INT, p_fecha DATE) RETURNS INT
    READS SQL DATA
BEGIN
    DECLARE v_id INT DEFAULT NULL;

    SELECT ID_suspension INTO v_id
      FROM Suspension_estudiante
     WHERE ID_estudiante = p_id_estudiante
       AND Estado = 1
       AND p_fecha BETWEEN Fecha_inicio AND Fecha_fin
     ORDER BY Fecha_inicio DESC
     LIMIT 1;

    RETURN v_id;
END$$

-- Cuántos días lectivos tiene la jornada entre dos fechas (inclusive).
-- Pensada para rangos cortos, como una suspensión dentro de un bimestre.
DROP FUNCTION IF EXISTS fn_dias_lectivos_rango$$
CREATE FUNCTION fn_dias_lectivos_rango(p_id_jornada INT, p_desde DATE, p_hasta DATE) RETURNS INT
    READS SQL DATA
BEGIN
    DECLARE v_dia DATE;
    DECLARE v_total INT DEFAULT 0;

    IF p_id_jornada IS NULL OR p_desde IS NULL OR p_hasta IS NULL OR p_hasta < p_desde THEN
        RETURN 0;
    END IF;

    SET v_dia = p_desde;
    WHILE v_dia <= p_hasta AND DATEDIFF(v_dia, p_desde) <= 400 DO
        SET v_total = v_total + fn_es_dia_lectivo(p_id_jornada, v_dia);
        SET v_dia = DATE_ADD(v_dia, INTERVAL 1 DAY);
    END WHILE;

    RETURN v_total;
END$$

-- Estado de asistencia según la hora de llegada:
-- 1 Presente (hasta Hora_inicio + Tolerancia_min, inclusive)
-- 2 Tarde    (después de la tolerancia y antes de Hora_fin)
-- NULL       fuera de horario (antes de la apertura o desde Hora_fin)
DROP FUNCTION IF EXISTS fn_estado_por_hora$$
CREATE FUNCTION fn_estado_por_hora(p_id_jornada INT, p_hora TIME) RETURNS INT
    READS SQL DATA
BEGIN
    DECLARE v_inicio TIME;
    DECLARE v_fin    TIME;
    DECLARE v_tol    INT;
    DECLARE v_ant    INT;

    SELECT Hora_inicio, Hora_fin, Tolerancia_min, Anticipacion_min
      INTO v_inicio, v_fin, v_tol, v_ant
      FROM Jornada
     WHERE ID_jornada = p_id_jornada;

    IF v_inicio IS NULL OR p_hora IS NULL THEN
        RETURN NULL;
    END IF;

    IF p_hora < SUBTIME(v_inicio, SEC_TO_TIME(v_ant * 60)) OR p_hora >= v_fin THEN
        RETURN NULL;
    END IF;

    IF p_hora <= ADDTIME(v_inicio, SEC_TO_TIME(v_tol * 60)) THEN
        RETURN 1;
    END IF;

    RETURN 2;
END$$

-- Estado de una asignación docente derivado de sus fechas.
-- 4 Cancelada se conserva; 3 Programada si aún no inicia; 2 Finalizada si
-- ya pasó su fin (o el 31/12 del año de la sección); 1 Activa en otro caso.
DROP FUNCTION IF EXISTS fn_estado_asignacion$$
CREATE FUNCTION fn_estado_asignacion(
    p_fecha_inicio DATE,
    p_fecha_fin    DATE,
    p_anio         INT,
    p_estado       INT,
    p_hoy          DATE
) RETURNS TINYINT
    DETERMINISTIC NO SQL
BEGIN
    IF p_estado = 4 THEN
        RETURN 4;
    END IF;
    IF p_hoy < p_fecha_inicio THEN
        RETURN 3;
    END IF;
    IF p_hoy > COALESCE(p_fecha_fin, fn_fin_anio(p_anio)) THEN
        RETURN 2;
    END IF;
    RETURN 1;
END$$


-- ---------------------------------------------------------------------
-- 6.2 Auxiliares de control
-- ---------------------------------------------------------------------

-- Lanza un error de negocio (SQLSTATE 45000) con el mensaje recortado.
DROP PROCEDURE IF EXISTS prv_error$$
CREATE PROCEDURE prv_error(IN p_mensaje VARCHAR(500))
BEGIN
    DECLARE v_mensaje VARCHAR(128);
    SET v_mensaje = LEFT(COALESCE(p_mensaje, 'Error no especificado.'), 128);
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_mensaje;
END$$

-- Impide que un procedimiento público se ejecute dentro de una transacción
-- abierta por el llamador. Si performance_schema no está disponible, la
-- verificación se omite (no bloquea).
DROP PROCEDURE IF EXISTS prv_validar_sin_transaccion$$
CREATE PROCEDURE prv_validar_sin_transaccion()
BEGIN
    DECLARE v_activas INT DEFAULT 0;
    DECLARE v_disponible TINYINT DEFAULT 1;

    BEGIN
        DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET v_disponible = 0;
        SELECT COUNT(*) INTO v_activas
          FROM performance_schema.events_transactions_current
         WHERE THREAD_ID = PS_CURRENT_THREAD_ID()
           AND STATE = 'ACTIVE';
    END;

    IF v_disponible = 1 AND v_activas > 0 THEN
        CALL prv_error('Este procedimiento maneja su propia transacción; no lo llame dentro de otra transacción abierta.');
    END IF;
END$$

-- Usado por los triggers de las tablas protegidas: solo acepta escrituras
-- que vienen de un procedimiento público (marca @asistencia_qr_contexto).
DROP PROCEDURE IF EXISTS prv_exigir_contexto$$
CREATE PROCEDURE prv_exigir_contexto(IN p_tabla VARCHAR(64))
BEGIN
    IF @asistencia_qr_contexto IS NULL THEN
        CALL prv_error(CONCAT('Modificación directa no permitida en ', p_tabla,
                              '. Use los procedimientos almacenados correspondientes.'));
    END IF;
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 6.3 Año académico, bimestres y días no laborables
-- ---------------------------------------------------------------------

DELIMITER $$

-- Crea el año, sus 4 bimestres y la fila de fechas (vacía) de cada
-- bimestre para cada jornada, todo en una sola transacción.
-- Reemplaza a sp_inicializar_anio_academico + sp_crear_anio_academico +
-- sp_generar_periodos_jornada (antes podía quedar a medias).
-- EJEMPLO: CALL sp_crear_anio_academico(2027);
DROP PROCEDURE IF EXISTS sp_crear_anio_academico$$
CREATE PROCEDURE sp_crear_anio_academico(IN p_anio INT)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_periodos INT DEFAULT 0;
    DECLARE v_filas_jornada INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    IF p_anio IS NULL OR p_anio NOT BETWEEN 2000 AND 2100 THEN
        CALL prv_error('Año académico inválido. Debe estar entre 2000 y 2100.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_crear_anio_academico';

    IF EXISTS (SELECT 1 FROM Ciclo_escolar WHERE Anio = p_anio) THEN
        CALL prv_error(CONCAT('El año académico ', p_anio, ' ya existe.'));
    END IF;

    INSERT INTO Ciclo_escolar (Anio) VALUES (p_anio);

    INSERT INTO Periodo_acad (Anio, Unidad)
    VALUES (p_anio, 1), (p_anio, 2), (p_anio, 3), (p_anio, 4);

    INSERT INTO Periodo_jornada (ID_periodo, ID_jornada)
    SELECT p.ID_periodo, j.ID_jornada
      FROM Periodo_acad p
     CROSS JOIN Jornada j
     WHERE p.Anio = p_anio;

    SELECT COUNT(*) INTO v_periodos FROM Periodo_acad WHERE Anio = p_anio;
    IF v_periodos <> 4 THEN
        CALL prv_error('No se generaron exactamente 4 bimestres.');
    END IF;

    SELECT COUNT(*) INTO v_filas_jornada
      FROM Periodo_jornada pj
      JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
     WHERE p.Anio = p_anio;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p_anio AS Anio, v_periodos AS Bimestres, v_filas_jornada AS Periodos_jornada;
END$$

-- Reparación idempotente: crea las filas de Periodo_jornada que falten
-- para un año (normalmente no hace falta: al crear una jornada nueva un
-- trigger genera sus filas para todos los años).
DROP PROCEDURE IF EXISTS sp_generar_periodos_jornada$$
CREATE PROCEDURE sp_generar_periodos_jornada(IN p_anio INT)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_insertadas INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_generar_periodos_jornada';

    IF (SELECT COUNT(*) FROM Periodo_acad WHERE Anio = p_anio) <> 4 THEN
        CALL prv_error(CONCAT('El año ', COALESCE(p_anio, 'NULL'), ' no existe o no tiene 4 bimestres.'));
    END IF;

    INSERT INTO Periodo_jornada (ID_periodo, ID_jornada)
    SELECT p.ID_periodo, j.ID_jornada
      FROM Periodo_acad p
     CROSS JOIN Jornada j
     WHERE p.Anio = p_anio
       AND NOT EXISTS (SELECT 1 FROM Periodo_jornada pj
                        WHERE pj.ID_periodo = p.ID_periodo
                          AND pj.ID_jornada = j.ID_jornada);

    SET v_insertadas = ROW_COUNT();

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT v_insertadas AS Filas_creadas;
END$$

-- Configura las fechas de los 4 bimestres de una jornada en una sola
-- operación. Reglas: fechas dentro del año, fin >= inicio, cada bimestre
-- empieza exactamente el día siguiente al fin del anterior.
-- Además valida los datos ya registrados: ninguna asistencia ni cierre
-- de la jornada puede quedar fuera del año configurado, y ninguna
-- incidencia actitudinal puede cambiar de bimestre.
-- EJEMPLO:
-- CALL sp_configurar_bimestres_jornada(2026, 1,
--      '2026-01-05','2026-03-20', '2026-03-21','2026-05-15',
--      '2026-05-16','2026-07-31', '2026-08-01','2026-10-30');
DROP PROCEDURE IF EXISTS sp_configurar_bimestres_jornada$$
CREATE PROCEDURE sp_configurar_bimestres_jornada(
    IN p_anio       INT,
    IN p_id_jornada INT,
    IN p_b1_inicio  DATE, IN p_b1_fin DATE,
    IN p_b2_inicio  DATE, IN p_b2_fin DATE,
    IN p_b3_inicio  DATE, IN p_b3_fin DATE,
    IN p_b4_inicio  DATE, IN p_b4_fin DATE
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_filas INT DEFAULT 0;
    DECLARE v_p1 INT; DECLARE v_p2 INT; DECLARE v_p3 INT; DECLARE v_p4 INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    -- Validaciones de parámetros (antes de abrir la transacción).
    IF p_b1_inicio IS NULL OR p_b1_fin IS NULL OR p_b2_inicio IS NULL OR p_b2_fin IS NULL
       OR p_b3_inicio IS NULL OR p_b3_fin IS NULL OR p_b4_inicio IS NULL OR p_b4_fin IS NULL THEN
        CALL prv_error('Debe indicar inicio y fin de los 4 bimestres.');
    END IF;

    IF p_b1_fin < p_b1_inicio OR p_b2_fin < p_b2_inicio
       OR p_b3_fin < p_b3_inicio OR p_b4_fin < p_b4_inicio THEN
        CALL prv_error('La fecha de fin de un bimestre no puede ser anterior a su inicio.');
    END IF;

    IF YEAR(p_b1_inicio) <> p_anio OR YEAR(p_b4_fin) <> p_anio THEN
        CALL prv_error(CONCAT('Las fechas de los bimestres deben pertenecer al año ', p_anio, '.'));
    END IF;

    IF p_b2_inicio <> DATE_ADD(p_b1_fin, INTERVAL 1 DAY) THEN
        CALL prv_error('El bimestre 2 debe iniciar exactamente el día siguiente al fin del bimestre 1.');
    END IF;
    IF p_b3_inicio <> DATE_ADD(p_b2_fin, INTERVAL 1 DAY) THEN
        CALL prv_error('El bimestre 3 debe iniciar exactamente el día siguiente al fin del bimestre 2.');
    END IF;
    IF p_b4_inicio <> DATE_ADD(p_b3_fin, INTERVAL 1 DAY) THEN
        CALL prv_error('El bimestre 4 debe iniciar exactamente el día siguiente al fin del bimestre 3.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_configurar_bimestres_jornada';

    IF NOT EXISTS (SELECT 1 FROM Jornada WHERE ID_jornada = p_id_jornada) THEN
        CALL prv_error('La jornada indicada no existe.');
    END IF;

    -- Bloquea las 4 filas de la jornada en el año.
    SELECT COUNT(*) INTO v_filas
      FROM Periodo_jornada pj
      JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
     WHERE p.Anio = p_anio AND pj.ID_jornada = p_id_jornada
       FOR UPDATE;

    IF v_filas <> 4 THEN
        CALL prv_error(CONCAT('El año ', COALESCE(p_anio, 'NULL'),
                              ' no existe o le faltan bimestres para esta jornada.'));
    END IF;

    SELECT MAX(CASE WHEN Unidad = 1 THEN ID_periodo END),
           MAX(CASE WHEN Unidad = 2 THEN ID_periodo END),
           MAX(CASE WHEN Unidad = 3 THEN ID_periodo END),
           MAX(CASE WHEN Unidad = 4 THEN ID_periodo END)
      INTO v_p1, v_p2, v_p3, v_p4
      FROM Periodo_acad WHERE Anio = p_anio;

    -- Datos existentes: asistencias y cierres deben quedar dentro del año.
    IF EXISTS (SELECT 1
                 FROM Asistencia a
                 JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
                 JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                WHERE gs.ID_jornada = p_id_jornada AND gs.Anio = p_anio
                  AND (a.Fecha < p_b1_inicio OR a.Fecha > p_b4_fin)) THEN
        CALL prv_error('Hay asistencias registradas que quedarían fuera de los bimestres indicados.');
    END IF;

    IF EXISTS (SELECT 1 FROM Cierre_asistencia
                WHERE ID_jornada = p_id_jornada AND YEAR(Fecha) = p_anio
                  AND (Fecha < p_b1_inicio OR Fecha > p_b4_fin)) THEN
        CALL prv_error('Hay días ya cerrados que quedarían fuera de los bimestres indicados.');
    END IF;

    -- Datos existentes: ninguna incidencia actitudinal puede cambiar de bimestre.
    IF EXISTS (SELECT 1
                 FROM Solicitud_actitudinal s
                 JOIN Historial_estudiante h ON h.ID_historial = s.ID_historial
                 JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                WHERE gs.ID_jornada = p_id_jornada AND gs.Anio = p_anio
                  AND s.ID_periodo <> CASE
                        WHEN s.Fecha_incidencia BETWEEN p_b1_inicio AND p_b1_fin THEN v_p1
                        WHEN s.Fecha_incidencia BETWEEN p_b2_inicio AND p_b2_fin THEN v_p2
                        WHEN s.Fecha_incidencia BETWEEN p_b3_inicio AND p_b3_fin THEN v_p3
                        WHEN s.Fecha_incidencia BETWEEN p_b4_inicio AND p_b4_fin THEN v_p4
                        ELSE -1 END) THEN
        CALL prv_error('Hay incidencias actitudinales que cambiarían de bimestre con estas fechas.');
    END IF;

    -- Se vacían de B4 a B1 y se llenan de B1 a B4: así el trigger de
    -- Periodo_jornada valida la continuidad fila por fila.
    UPDATE Periodo_jornada SET Fecha_inicio = NULL, Fecha_fin = NULL
     WHERE ID_periodo = v_p4 AND ID_jornada = p_id_jornada;
    UPDATE Periodo_jornada SET Fecha_inicio = NULL, Fecha_fin = NULL
     WHERE ID_periodo = v_p3 AND ID_jornada = p_id_jornada;
    UPDATE Periodo_jornada SET Fecha_inicio = NULL, Fecha_fin = NULL
     WHERE ID_periodo = v_p2 AND ID_jornada = p_id_jornada;
    UPDATE Periodo_jornada SET Fecha_inicio = NULL, Fecha_fin = NULL
     WHERE ID_periodo = v_p1 AND ID_jornada = p_id_jornada;

    UPDATE Periodo_jornada SET Fecha_inicio = p_b1_inicio, Fecha_fin = p_b1_fin
     WHERE ID_periodo = v_p1 AND ID_jornada = p_id_jornada;
    UPDATE Periodo_jornada SET Fecha_inicio = p_b2_inicio, Fecha_fin = p_b2_fin
     WHERE ID_periodo = v_p2 AND ID_jornada = p_id_jornada;
    UPDATE Periodo_jornada SET Fecha_inicio = p_b3_inicio, Fecha_fin = p_b3_fin
     WHERE ID_periodo = v_p3 AND ID_jornada = p_id_jornada;
    UPDATE Periodo_jornada SET Fecha_inicio = p_b4_inicio, Fecha_fin = p_b4_fin
     WHERE ID_periodo = v_p4 AND ID_jornada = p_id_jornada;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p.Anio, p.Unidad AS Bimestre, j.Nombre_jornada, pj.Fecha_inicio, pj.Fecha_fin
      FROM Periodo_jornada pj
      JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
      JOIN Jornada j ON j.ID_jornada = pj.ID_jornada
     WHERE p.Anio = p_anio AND pj.ID_jornada = p_id_jornada
     ORDER BY p.Unidad;
END$$

-- Registra (o reactiva) un feriado o suspensión. p_id_jornada NULL lo
-- aplica a TODAS las jornadas en una sola transacción.
-- Tipo: 'FERIADO' o 'SUSPENSION'. Al reactivar uno anulado se conserva el
-- rastro de su última anulación (motivo, usuario y fecha).
-- EJEMPLO: CALL sp_registrar_dia_no_laborable(NULL, '2026-09-15', 'FERIADO', 'Día de la Independencia');
DROP PROCEDURE IF EXISTS sp_registrar_dia_no_laborable$$
CREATE PROCEDURE sp_registrar_dia_no_laborable(
    IN p_id_jornada INT,
    IN p_fecha      DATE,
    IN p_tipo       VARCHAR(10),
    IN p_motivo     VARCHAR(255)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_tipo VARCHAR(10);
    DECLARE v_jornadas INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_tipo = UPPER(TRIM(p_tipo));

    IF p_fecha IS NULL THEN
        CALL prv_error('La fecha es obligatoria.');
    END IF;
    IF v_tipo IS NULL OR v_tipo NOT IN ('FERIADO', 'SUSPENSION') THEN
        CALL prv_error('Tipo inválido. Use FERIADO o SUSPENSION.');
    END IF;
    IF p_motivo IS NULL OR CHAR_LENGTH(TRIM(p_motivo)) = 0 THEN
        CALL prv_error('El motivo es obligatorio.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_registrar_dia_no_laborable';

    IF p_id_jornada IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM Jornada WHERE ID_jornada = p_id_jornada) THEN
        CALL prv_error('La jornada indicada no existe.');
    END IF;

    INSERT INTO Dia_no_laborable_jornada (ID_jornada, Fecha, Tipo, Motivo, Estado)
    SELECT * FROM (
        SELECT j.ID_jornada AS n_jornada, p_fecha AS n_fecha, v_tipo AS n_tipo,
               TRIM(p_motivo) AS n_motivo, 1 AS n_estado
          FROM Jornada j
         WHERE p_id_jornada IS NULL OR j.ID_jornada = p_id_jornada
    ) AS nuevo
    ON DUPLICATE KEY UPDATE
        Tipo   = nuevo.n_tipo,
        Motivo = nuevo.n_motivo,
        Estado = 1;

    SELECT COUNT(*) INTO v_jornadas
      FROM Jornada j WHERE p_id_jornada IS NULL OR j.ID_jornada = p_id_jornada;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p_fecha AS Fecha, v_tipo AS Tipo, v_jornadas AS Jornadas_afectadas;
END$$

-- Anula un feriado o suspensión vigente (Estado = 2; la fila se conserva).
-- p_id_jornada NULL lo anula en todas las jornadas que lo tengan vigente.
-- Si el día ya pasó (o es hoy y la jornada ya terminó), el día vuelve a
-- ser lectivo sin cierre, así que se cierra en la misma transacción: se
-- generan las ausencias de quienes no tienen registro. Un día futuro solo
-- se anula; lo cerrará el evento cuando termine la jornada.
-- Es la única forma de anular: la tabla no admite escrituras directas.
-- Queda el rastro en cada fila anulada: motivo, usuario y fecha/hora.
-- Solo los Administradores pueden anular; eso lo valida el backend antes
-- de llamar. La base no conoce los roles: guarda el usuario que recibe.
-- EJEMPLO: CALL sp_anular_dia_no_laborable(NULL, '2026-09-15', 'El asueto se trasladó al viernes', 'admin@colegio');
DROP PROCEDURE IF EXISTS sp_anular_dia_no_laborable$$
CREATE PROCEDURE sp_anular_dia_no_laborable(
    IN p_id_jornada INT,
    IN p_fecha      DATE,
    IN p_motivo     VARCHAR(255),
    IN p_usuario    VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_motivo VARCHAR(255);
    DECLARE v_ahora DATETIME;
    DECLARE v_hoy DATE;
    DECLARE v_hora_actual TIME;
    DECLARE v_jornada INT DEFAULT 0;
    DECLARE v_hora_fin TIME;
    DECLARE v_vigentes INT DEFAULT 0;
    DECLARE v_anuladas INT DEFAULT 0;
    DECLARE v_cerrados INT DEFAULT 0;
    DECLARE v_generadas INT DEFAULT 0;
    DECLARE v_total_generadas INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo), '');

    IF p_fecha IS NULL THEN
        CALL prv_error('La fecha es obligatoria.');
    END IF;
    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar el motivo de la anulación.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;

    SET v_ahora = fn_ahora();
    SET v_hoy = DATE(v_ahora);
    SET v_hora_actual = TIME(v_ahora);

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_anular_dia_no_laborable';

    IF p_id_jornada IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM Jornada WHERE ID_jornada = p_id_jornada) THEN
        CALL prv_error('La jornada indicada no existe.');
    END IF;

    SELECT COUNT(*) INTO v_vigentes
      FROM Dia_no_laborable_jornada
     WHERE Fecha = p_fecha
       AND (p_id_jornada IS NULL OR ID_jornada = p_id_jornada)
       AND Estado = 1
       FOR UPDATE;

    IF v_vigentes = 0 THEN
        CALL prv_error(CONCAT('No hay feriado ni suspensión vigente el ', p_fecha,
                              IF(p_id_jornada IS NULL, '.', ' para la jornada indicada.')));
    END IF;

    -- Una jornada a la vez, en orden de ID (sin cursor).
    lazo_jornadas: LOOP
        SELECT MIN(ID_jornada) INTO v_jornada
          FROM Dia_no_laborable_jornada
         WHERE Fecha = p_fecha
           AND (p_id_jornada IS NULL OR ID_jornada = p_id_jornada)
           AND Estado = 1
           AND ID_jornada > v_jornada;

        IF v_jornada IS NULL THEN
            LEAVE lazo_jornadas;
        END IF;

        UPDATE Dia_no_laborable_jornada
           SET Estado            = 2,
               Motivo_anulacion  = v_motivo,
               Usuario_anulacion = TRIM(p_usuario),
               Fecha_anulacion   = v_ahora
         WHERE ID_jornada = v_jornada AND Fecha = p_fecha;
        SET v_anuladas = v_anuladas + 1;

        SELECT Hora_fin INTO v_hora_fin FROM Jornada WHERE ID_jornada = v_jornada;

        IF (p_fecha < v_hoy OR (p_fecha = v_hoy AND v_hora_actual >= v_hora_fin))
           AND fn_es_dia_lectivo(v_jornada, p_fecha) = 1
           AND NOT EXISTS (SELECT 1 FROM Cierre_asistencia
                            WHERE ID_jornada = v_jornada AND Fecha = p_fecha) THEN
            CALL prv_cerrar_asistencia_dia(v_jornada, p_fecha, TRIM(p_usuario), v_generadas);
            SET v_cerrados = v_cerrados + 1;
            SET v_total_generadas = v_total_generadas + v_generadas;
        END IF;
    END LOOP;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p_fecha AS Fecha,
           v_anuladas AS Jornadas_anuladas,
           v_cerrados AS Dias_cerrados,
           v_total_generadas AS Ausencias_generadas;
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 6.4 Asignación de docentes guía
--     El estado (Activa/Programada/Finalizada) lo calcula el trigger a
--     partir de las fechas en cada escritura; prv_sincronizar_asignaciones
--     lo actualiza cuando pasa el tiempo. Los procedimientos buscan al
--     docente vigente POR FECHAS, no por el estado almacenado.
-- ---------------------------------------------------------------------

DELIMITER $$

-- Crea una asignación en un rango que no choque con otra de la sección.
-- p_fecha_fin NULL = hasta el 31/12 del año de la sección.
-- EJEMPLO: CALL sp_asignar_docente(10, 3, '2026-01-05', NULL, NULL);
DROP PROCEDURE IF EXISTS sp_asignar_docente$$
CREATE PROCEDURE sp_asignar_docente(
    IN p_id_gradoseccion INT,
    IN p_id_docente      INT,
    IN p_fecha_inicio    DATE,
    IN p_fecha_fin       DATE,
    IN p_motivo_cambio   VARCHAR(255)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_anio INT DEFAULT NULL;
    DECLARE v_estado_docente INT DEFAULT NULL;
    DECLARE v_id INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    IF p_fecha_inicio IS NULL THEN
        CALL prv_error('La fecha de inicio es obligatoria.');
    END IF;
    IF p_fecha_fin IS NOT NULL AND p_fecha_fin < p_fecha_inicio THEN
        CALL prv_error('La fecha de fin no puede ser anterior a la fecha de inicio.');
    END IF;
    IF p_fecha_fin IS NOT NULL AND (p_motivo_cambio IS NULL OR CHAR_LENGTH(TRIM(p_motivo_cambio)) = 0) THEN
        CALL prv_error('Debe indicar un motivo cuando la asignación tiene fecha de fin.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_asignar_docente';

    -- Bloquea la sección: serializa asignaciones concurrentes.
    SELECT Anio INTO v_anio FROM Grado_seccion
     WHERE ID_gradoseccion = p_id_gradoseccion FOR UPDATE;
    IF v_anio IS NULL THEN
        CALL prv_error('La sección indicada no existe.');
    END IF;

    SELECT Estado INTO v_estado_docente FROM Docente_guia
     WHERE ID_docente = p_id_docente FOR SHARE;
    IF v_estado_docente IS NULL THEN
        CALL prv_error('El docente indicado no existe.');
    END IF;
    IF v_estado_docente <> 1 THEN
        CALL prv_error('El docente indicado está inactivo y no puede recibir asignaciones.');
    END IF;

    -- Fechas dentro del año de la sección y sin traslapes: lo valida el
    -- trigger trg_asignacion_bi con mensajes específicos.
    INSERT INTO Asignacion_docente (ID_gradoseccion, ID_docente, Fecha_inicio, Fecha_fin, Motivo_cambio)
    VALUES (p_id_gradoseccion, p_id_docente, p_fecha_inicio, p_fecha_fin,
            NULLIF(TRIM(p_motivo_cambio), ''));

    SET v_id = LAST_INSERT_ID();

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT ID_asignacion, Estado FROM Asignacion_docente WHERE ID_asignacion = v_id;
END$$

-- Cambia el docente de la sección a partir de p_fecha_cambio.
--  * El docente vigente en esa fecha termina el día anterior (si empezó ese
--    mismo día, su asignación se CANCELA porque nunca llegó a ejercer).
--  * Las asignaciones programadas posteriores se CANCELAN (antes se
--    borraban físicamente).
--  * Si p_fecha_cambio es futura, el docente actual sigue Activo hasta el
--    día anterior y el nuevo queda Programado.
-- EJEMPLO: CALL sp_cambiar_docente(10, 5, '2026-06-01', 'Licencia por maternidad');
DROP PROCEDURE IF EXISTS sp_cambiar_docente$$
CREATE PROCEDURE sp_cambiar_docente(
    IN p_id_gradoseccion  INT,
    IN p_id_docente_nuevo INT,
    IN p_fecha_cambio     DATE,
    IN p_motivo_cambio    VARCHAR(255)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_anio INT DEFAULT NULL;
    DECLARE v_estado_docente INT DEFAULT NULL;
    DECLARE v_id_actual INT DEFAULT NULL;
    DECLARE v_docente_actual INT DEFAULT NULL;
    DECLARE v_inicio_actual DATE DEFAULT NULL;
    DECLARE v_motivo VARCHAR(255);
    DECLARE v_id INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo_cambio), '');

    IF p_fecha_cambio IS NULL THEN
        CALL prv_error('La fecha de cambio es obligatoria.');
    END IF;
    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar un motivo para el cambio de docente.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_cambiar_docente';

    SELECT Anio INTO v_anio FROM Grado_seccion
     WHERE ID_gradoseccion = p_id_gradoseccion FOR UPDATE;
    IF v_anio IS NULL THEN
        CALL prv_error('La sección indicada no existe.');
    END IF;
    IF YEAR(p_fecha_cambio) <> v_anio THEN
        CALL prv_error(CONCAT('La fecha de cambio debe pertenecer al año de la sección (', v_anio, ').'));
    END IF;

    SELECT Estado INTO v_estado_docente FROM Docente_guia
     WHERE ID_docente = p_id_docente_nuevo FOR SHARE;
    IF v_estado_docente IS NULL THEN
        CALL prv_error('El nuevo docente no existe.');
    END IF;
    IF v_estado_docente <> 1 THEN
        CALL prv_error('El nuevo docente está inactivo y no puede ser asignado.');
    END IF;

    -- Docente vigente en la fecha del cambio (por fechas, no por estado).
    SELECT a.ID_asignacion, a.ID_docente, a.Fecha_inicio
      INTO v_id_actual, v_docente_actual, v_inicio_actual
      FROM Asignacion_docente a
     WHERE a.ID_gradoseccion = p_id_gradoseccion
       AND a.Estado <> 4
       AND a.Fecha_inicio <= p_fecha_cambio
       AND COALESCE(a.Fecha_fin, fn_fin_anio(v_anio)) >= p_fecha_cambio
     ORDER BY a.Fecha_inicio DESC
     LIMIT 1
       FOR UPDATE;

    IF v_id_actual IS NULL THEN
        CALL prv_error('La sección no tiene docente en esa fecha. Use sp_asignar_docente.');
    END IF;
    IF v_docente_actual = p_id_docente_nuevo THEN
        CALL prv_error('El docente seleccionado ya es el docente de la sección en esa fecha.');
    END IF;

    -- Un cambio retroactivo no puede reescribir asignaciones posteriores
    -- que ya iniciaron (son historia real).
    IF EXISTS (SELECT 1 FROM Asignacion_docente
                WHERE ID_gradoseccion = p_id_gradoseccion
                  AND Estado <> 4
                  AND Fecha_inicio > p_fecha_cambio
                  AND Fecha_inicio <= fn_hoy()) THEN
        CALL prv_error('Hay asignaciones posteriores a la fecha de cambio que ya iniciaron.');
    END IF;

    -- Programaciones posteriores al cambio (aún no inician): se cancelan,
    -- no se borran.
    UPDATE Asignacion_docente
       SET Estado = 4,
           Motivo_cambio = LEFT(CONCAT('Cancelada por cambio de docente: ', v_motivo), 255)
     WHERE ID_gradoseccion = p_id_gradoseccion
       AND Estado <> 4
       AND Fecha_inicio > p_fecha_cambio;

    IF v_inicio_actual = p_fecha_cambio THEN
        UPDATE Asignacion_docente
           SET Estado = 4,
               Motivo_cambio = LEFT(CONCAT('Reemplazada desde su inicio: ', v_motivo), 255)
         WHERE ID_asignacion = v_id_actual;
    ELSE
        UPDATE Asignacion_docente
           SET Fecha_fin = DATE_SUB(p_fecha_cambio, INTERVAL 1 DAY),
               Motivo_cambio = v_motivo
         WHERE ID_asignacion = v_id_actual;
    END IF;

    INSERT INTO Asignacion_docente (ID_gradoseccion, ID_docente, Fecha_inicio, Fecha_fin, Motivo_cambio)
    VALUES (p_id_gradoseccion, p_id_docente_nuevo, p_fecha_cambio, NULL, NULL);

    SET v_id = LAST_INSERT_ID();

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT ID_asignacion, Estado FROM Asignacion_docente WHERE ID_asignacion = v_id;
END$$

-- Termina la asignación vigente en p_fecha_fin sin reemplazo. Si la fecha
-- es futura, el docente sigue Activo hasta ese día. Las asignaciones
-- programadas para después no se tocan.
-- EJEMPLO: CALL sp_quitar_docente(10, '2026-06-30', 'Renuncia');
DROP PROCEDURE IF EXISTS sp_quitar_docente$$
CREATE PROCEDURE sp_quitar_docente(
    IN p_id_gradoseccion INT,
    IN p_fecha_fin       DATE,
    IN p_motivo_cambio   VARCHAR(255)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_anio INT DEFAULT NULL;
    DECLARE v_id_actual INT DEFAULT NULL;
    DECLARE v_motivo VARCHAR(255);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo_cambio), '');

    IF p_fecha_fin IS NULL THEN
        CALL prv_error('La fecha de finalización es obligatoria.');
    END IF;
    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar el motivo por el cual se retira al docente.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_quitar_docente';

    SELECT Anio INTO v_anio FROM Grado_seccion
     WHERE ID_gradoseccion = p_id_gradoseccion FOR UPDATE;
    IF v_anio IS NULL THEN
        CALL prv_error('La sección indicada no existe.');
    END IF;

    SELECT a.ID_asignacion INTO v_id_actual
      FROM Asignacion_docente a
     WHERE a.ID_gradoseccion = p_id_gradoseccion
       AND a.Estado <> 4
       AND a.Fecha_inicio <= p_fecha_fin
       AND COALESCE(a.Fecha_fin, fn_fin_anio(v_anio)) >= p_fecha_fin
     ORDER BY a.Fecha_inicio DESC
     LIMIT 1
       FOR UPDATE;

    IF v_id_actual IS NULL THEN
        CALL prv_error('La sección no tiene un docente asignado en esa fecha.');
    END IF;

    UPDATE Asignacion_docente
       SET Fecha_fin = p_fecha_fin,
           Motivo_cambio = v_motivo
     WHERE ID_asignacion = v_id_actual;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT ID_asignacion, Fecha_fin, Estado FROM Asignacion_docente WHERE ID_asignacion = v_id_actual;
END$$

-- Cancela una asignación que todavía no inicia (Programada).
-- EJEMPLO: CALL sp_cancelar_asignacion_docente(25, 'Cambio de planificación');
DROP PROCEDURE IF EXISTS sp_cancelar_asignacion_docente$$
CREATE PROCEDURE sp_cancelar_asignacion_docente(
    IN p_id_asignacion INT,
    IN p_motivo        VARCHAR(255)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_inicio DATE DEFAULT NULL;
    DECLARE v_estado INT DEFAULT NULL;
    DECLARE v_motivo VARCHAR(255);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo), '');
    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar el motivo de la cancelación.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_cancelar_asignacion_docente';

    SELECT Fecha_inicio, Estado INTO v_inicio, v_estado
      FROM Asignacion_docente WHERE ID_asignacion = p_id_asignacion FOR UPDATE;

    IF v_inicio IS NULL THEN
        CALL prv_error('La asignación indicada no existe.');
    END IF;
    IF v_estado = 4 THEN
        CALL prv_error('La asignación ya está cancelada.');
    END IF;
    IF v_inicio <= fn_hoy() THEN
        CALL prv_error('La asignación ya inició; use sp_quitar_docente o sp_cambiar_docente.');
    END IF;

    UPDATE Asignacion_docente SET Estado = 4, Motivo_cambio = v_motivo
     WHERE ID_asignacion = p_id_asignacion;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p_id_asignacion AS ID_asignacion, 4 AS Estado;
END$$

-- Privado: recalcula el estado almacenado de las asignaciones cuyo estado
-- cambió con el paso del tiempo (Programada → Activa → Finalizada).
DROP PROCEDURE IF EXISTS prv_sincronizar_asignaciones$$
CREATE PROCEDURE prv_sincronizar_asignaciones(OUT p_actualizadas INT)
BEGIN
    DECLARE v_hoy DATE;
    SET v_hoy = fn_hoy();

    UPDATE Asignacion_docente a
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = a.ID_gradoseccion
       SET a.Estado = fn_estado_asignacion(a.Fecha_inicio, a.Fecha_fin, gs.Anio, a.Estado, v_hoy)
     WHERE a.Estado <> 4
       AND a.Estado <> fn_estado_asignacion(a.Fecha_inicio, a.Fecha_fin, gs.Anio, a.Estado, v_hoy);

    SET p_actualizadas = ROW_COUNT();
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 6.5 Historial del estudiante
--     Cada acción crea una fila nueva (fotografía al momento de la acción).
--     Las filas anteriores solo se cierran; nunca se sobrescriben.
-- ---------------------------------------------------------------------

DELIMITER $$

-- Inscribe al estudiante en una sección del año. Si tenía una inscripción
-- abierta de un año anterior, la cierra el 31/12 de ese año (FIN_CICLO).
-- Tipo_ingreso = REINGRESO si ya fue retirado ese mismo año.
-- EJEMPLO: CALL sp_inscribir_estudiante(1, 10, '2026-01-05', NULL, 'admin@colegio');
DROP PROCEDURE IF EXISTS sp_inscribir_estudiante$$
CREATE PROCEDURE sp_inscribir_estudiante(
    IN p_id_estudiante   INT,
    IN p_id_gradoseccion INT,
    IN p_fecha_inicio    DATE,
    IN p_observacion     VARCHAR(255),
    IN p_usuario         VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_estado_est INT DEFAULT NULL;
    DECLARE v_anio INT DEFAULT NULL;
    DECLARE v_jornada INT DEFAULT NULL;
    DECLARE v_tipo VARCHAR(12);
    DECLARE v_id INT;
    DECLARE v_periodo INT;
    DECLARE v_actitudinal INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    IF p_fecha_inicio IS NULL THEN
        CALL prv_error('La fecha de inicio es obligatoria.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_inscribir_estudiante';

    -- Bloquea al estudiante: serializa operaciones sobre su historial.
    SELECT Estado INTO v_estado_est FROM Estudiante
     WHERE ID_estudiante = p_id_estudiante FOR UPDATE;
    IF v_estado_est IS NULL THEN
        CALL prv_error('El estudiante indicado no existe.');
    END IF;
    IF v_estado_est <> 1 THEN
        CALL prv_error('El estudiante está inactivo; actívelo antes de inscribirlo.');
    END IF;

    SELECT Anio, ID_jornada INTO v_anio, v_jornada
      FROM Grado_seccion WHERE ID_gradoseccion = p_id_gradoseccion;
    IF v_anio IS NULL THEN
        CALL prv_error('La sección indicada no existe.');
    END IF;
    IF YEAR(p_fecha_inicio) <> v_anio THEN
        CALL prv_error(CONCAT('La fecha de inicio debe pertenecer al año de la sección (', v_anio, ').'));
    END IF;

    IF EXISTS (SELECT 1 FROM Historial_estudiante h
                 JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                WHERE h.ID_estudiante = p_id_estudiante AND h.Fecha_fin IS NULL
                  AND gs.Anio > v_anio) THEN
        CALL prv_error('El estudiante tiene una inscripción abierta en un año posterior.');
    END IF;

    IF EXISTS (SELECT 1 FROM Historial_estudiante h
                 JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                WHERE h.ID_estudiante = p_id_estudiante AND h.Fecha_fin IS NULL
                  AND gs.Anio = v_anio) THEN
        CALL prv_error(CONCAT('El estudiante ya está inscrito en ', v_anio,
                              '. Para cambiarlo de sección use sp_trasladar_estudiante.'));
    END IF;

    -- Cierre de fin de ciclo de inscripciones abiertas de años anteriores.
    UPDATE Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
       SET h.Fecha_fin = fn_fin_anio(gs.Anio),
           h.Tipo_salida = 'FIN_CICLO',
           h.Usuario_cierre = TRIM(p_usuario)
     WHERE h.ID_estudiante = p_id_estudiante
       AND h.Fecha_fin IS NULL
       AND gs.Anio < v_anio;

    SET v_tipo = IF(EXISTS (SELECT 1 FROM Historial_estudiante h
                              JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                             WHERE h.ID_estudiante = p_id_estudiante
                               AND gs.Anio = v_anio
                               AND h.Tipo_salida = 'RETIRO'),
                    'REINGRESO', 'INSCRIPCION');

    -- Las fotografías y la validación de traslapes las hace trg_historial_bi.
    INSERT INTO Historial_estudiante
        (ID_estudiante, ID_gradoseccion, Fecha_inicio, Tipo_ingreso, Observacion_ingreso, Usuario_registro)
    VALUES
        (p_id_estudiante, p_id_gradoseccion, p_fecha_inicio, v_tipo,
         NULLIF(TRIM(p_observacion), ''), TRIM(p_usuario));

    SET v_id = LAST_INSERT_ID();

    -- Punteo actitudinal del bimestre en que inicia (si ya está configurado).
    SET v_periodo = fn_periodo_de_fecha(v_jornada, p_fecha_inicio);
    IF v_periodo IS NOT NULL THEN
        CALL prv_asegurar_actitudinal(p_id_estudiante, v_periodo, v_actitudinal);
    END IF;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT ID_historial, Tipo_ingreso, Grado_seccion_texto, Nombre_jornada, Fecha_inicio
      FROM Historial_estudiante WHERE ID_historial = v_id;
END$$

-- Traslada al estudiante a otra sección del MISMO año desde p_fecha_traslado.
-- La inscripción actual termina el día anterior (Tipo_salida TRASLADO) y
-- se crea una nueva (Tipo_ingreso TRASLADO). No puede haber asistencias ni
-- incidencias de la sección anterior desde la fecha de traslado.
-- EJEMPLO: CALL sp_trasladar_estudiante(1, 12, '2026-04-06', 'Cambio de jornada', 'admin@colegio');
DROP PROCEDURE IF EXISTS sp_trasladar_estudiante$$
CREATE PROCEDURE sp_trasladar_estudiante(
    IN p_id_estudiante           INT,
    IN p_id_gradoseccion_destino INT,
    IN p_fecha_traslado          DATE,
    IN p_motivo                  VARCHAR(255),
    IN p_usuario                 VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_estado_est INT DEFAULT NULL;
    DECLARE v_anio_destino INT DEFAULT NULL;
    DECLARE v_jornada_destino INT DEFAULT NULL;
    DECLARE v_hist INT DEFAULT NULL;
    DECLARE v_seccion_actual INT;
    DECLARE v_inicio_actual DATE;
    DECLARE v_fin_actual DATE;
    DECLARE v_motivo VARCHAR(255);
    DECLARE v_id INT;
    DECLARE v_periodo INT;
    DECLARE v_actitudinal INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo), '');

    IF p_fecha_traslado IS NULL THEN
        CALL prv_error('La fecha de traslado es obligatoria.');
    END IF;
    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar el motivo del traslado.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_trasladar_estudiante';

    SELECT Estado INTO v_estado_est FROM Estudiante
     WHERE ID_estudiante = p_id_estudiante FOR UPDATE;
    IF v_estado_est IS NULL THEN
        CALL prv_error('El estudiante indicado no existe.');
    END IF;
    IF v_estado_est <> 1 THEN
        CALL prv_error('El estudiante está inactivo.');
    END IF;

    SELECT Anio, ID_jornada INTO v_anio_destino, v_jornada_destino
      FROM Grado_seccion WHERE ID_gradoseccion = p_id_gradoseccion_destino;
    IF v_anio_destino IS NULL THEN
        CALL prv_error('La sección destino no existe.');
    END IF;
    IF YEAR(p_fecha_traslado) <> v_anio_destino THEN
        CALL prv_error(CONCAT('La fecha de traslado debe pertenecer al año de la sección destino (', v_anio_destino, ').'));
    END IF;

    SET v_hist = fn_historial_en_fecha(p_id_estudiante, p_fecha_traslado);
    IF v_hist IS NULL THEN
        CALL prv_error('El estudiante no tiene inscripción vigente en esa fecha. Use sp_inscribir_estudiante.');
    END IF;

    SELECT ID_gradoseccion, Fecha_inicio, Fecha_fin
      INTO v_seccion_actual, v_inicio_actual, v_fin_actual
      FROM Historial_estudiante WHERE ID_historial = v_hist FOR UPDATE;

    IF v_seccion_actual = p_id_gradoseccion_destino THEN
        CALL prv_error('El estudiante ya pertenece a la sección destino.');
    END IF;
    IF v_fin_actual IS NOT NULL THEN
        CALL prv_error('La inscripción vigente ya tiene fecha de cierre; no se puede trasladar.');
    END IF;
    IF v_inicio_actual >= p_fecha_traslado THEN
        CALL prv_error(CONCAT('El traslado debe ser posterior al inicio de la inscripción actual (', v_inicio_actual, ').'));
    END IF;
    IF EXISTS (SELECT 1 FROM Asistencia WHERE ID_historial = v_hist AND Fecha >= p_fecha_traslado) THEN
        CALL prv_error('Hay asistencias de la sección actual desde la fecha de traslado; corríjalas o use otra fecha.');
    END IF;
    IF EXISTS (SELECT 1 FROM Solicitud_actitudinal WHERE ID_historial = v_hist AND Fecha_incidencia >= p_fecha_traslado) THEN
        CALL prv_error('Hay incidencias actitudinales de la sección actual desde la fecha de traslado.');
    END IF;

    UPDATE Historial_estudiante
       SET Fecha_fin = DATE_SUB(p_fecha_traslado, INTERVAL 1 DAY),
           Tipo_salida = 'TRASLADO',
           Motivo_salida = v_motivo,
           Usuario_cierre = TRIM(p_usuario)
     WHERE ID_historial = v_hist;

    INSERT INTO Historial_estudiante
        (ID_estudiante, ID_gradoseccion, Fecha_inicio, Tipo_ingreso, Observacion_ingreso, Usuario_registro)
    VALUES
        (p_id_estudiante, p_id_gradoseccion_destino, p_fecha_traslado, 'TRASLADO', v_motivo, TRIM(p_usuario));

    SET v_id = LAST_INSERT_ID();

    SET v_periodo = fn_periodo_de_fecha(v_jornada_destino, p_fecha_traslado);
    IF v_periodo IS NOT NULL THEN
        CALL prv_asegurar_actitudinal(p_id_estudiante, v_periodo, v_actitudinal);
    END IF;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT ID_historial, Tipo_ingreso, Grado_seccion_texto, Nombre_jornada, Fecha_inicio
      FROM Historial_estudiante WHERE ID_historial = v_id;
END$$

-- Retira al estudiante: cierra su inscripción vigente con p_fecha_retiro
-- como último día. Con p_desactivar = 1 también lo marca inactivo (la
-- fecha de retiro no puede ser futura en ese caso).
-- EJEMPLO: CALL sp_retirar_estudiante(1, '2026-05-29', 'Cambio de colegio', 1, 'admin@colegio');
DROP PROCEDURE IF EXISTS sp_retirar_estudiante$$
CREATE PROCEDURE sp_retirar_estudiante(
    IN p_id_estudiante INT,
    IN p_fecha_retiro  DATE,
    IN p_motivo        VARCHAR(255),
    IN p_desactivar    TINYINT,
    IN p_usuario       VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_estado_est INT DEFAULT NULL;
    DECLARE v_hist INT DEFAULT NULL;
    DECLARE v_fin_actual DATE;
    DECLARE v_motivo VARCHAR(255);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo), '');

    IF p_fecha_retiro IS NULL THEN
        CALL prv_error('La fecha de retiro es obligatoria.');
    END IF;
    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar el motivo del retiro.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;
    IF COALESCE(p_desactivar, 0) = 1 AND p_fecha_retiro > fn_hoy() THEN
        CALL prv_error('Para desactivar al estudiante la fecha de retiro no puede ser futura.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_retirar_estudiante';

    SELECT Estado INTO v_estado_est FROM Estudiante
     WHERE ID_estudiante = p_id_estudiante FOR UPDATE;
    IF v_estado_est IS NULL THEN
        CALL prv_error('El estudiante indicado no existe.');
    END IF;

    SET v_hist = fn_historial_en_fecha(p_id_estudiante, p_fecha_retiro);
    IF v_hist IS NULL THEN
        CALL prv_error('El estudiante no tiene inscripción vigente en la fecha de retiro.');
    END IF;

    SELECT Fecha_fin INTO v_fin_actual
      FROM Historial_estudiante WHERE ID_historial = v_hist FOR UPDATE;
    IF v_fin_actual IS NOT NULL THEN
        CALL prv_error('La inscripción de esa fecha ya está cerrada.');
    END IF;
    IF EXISTS (SELECT 1 FROM Asistencia WHERE ID_historial = v_hist AND Fecha > p_fecha_retiro) THEN
        CALL prv_error('Hay asistencias registradas después de la fecha de retiro.');
    END IF;
    IF EXISTS (SELECT 1 FROM Solicitud_actitudinal WHERE ID_historial = v_hist AND Fecha_incidencia > p_fecha_retiro) THEN
        CALL prv_error('Hay incidencias actitudinales registradas después de la fecha de retiro.');
    END IF;

    UPDATE Historial_estudiante
       SET Fecha_fin = p_fecha_retiro,
           Tipo_salida = 'RETIRO',
           Motivo_salida = v_motivo,
           Usuario_cierre = TRIM(p_usuario)
     WHERE ID_historial = v_hist;

    IF COALESCE(p_desactivar, 0) = 1 AND v_estado_est = 1 THEN
        UPDATE Estudiante SET Estado = 2 WHERE ID_estudiante = p_id_estudiante;
    END IF;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT h.ID_historial, h.Fecha_fin, h.Tipo_salida, e.Estado AS Estado_estudiante
      FROM Historial_estudiante h
      JOIN Estudiante e ON e.ID_estudiante = h.ID_estudiante
     WHERE h.ID_historial = v_hist;
END$$

-- Privado: cierra al 31/12 de su año las inscripciones y asignaciones que
-- siguen abiertas de años anteriores (fin de ciclo escolar).
DROP PROCEDURE IF EXISTS prv_cerrar_ciclos_anteriores$$
CREATE PROCEDURE prv_cerrar_ciclos_anteriores(OUT p_historiales INT, OUT p_asignaciones INT)
BEGIN
    DECLARE v_anio_actual INT;
    SET v_anio_actual = YEAR(fn_hoy());

    UPDATE Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
       SET h.Fecha_fin = fn_fin_anio(gs.Anio),
           h.Tipo_salida = 'FIN_CICLO',
           h.Usuario_cierre = 'SISTEMA'
     WHERE h.Fecha_fin IS NULL
       AND gs.Anio < v_anio_actual;
    SET p_historiales = ROW_COUNT();

    UPDATE Asignacion_docente a
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = a.ID_gradoseccion
       SET a.Fecha_fin = fn_fin_anio(gs.Anio),
           a.Motivo_cambio = 'Finalización del ciclo escolar'
     WHERE a.Fecha_fin IS NULL
       AND a.Estado <> 4
       AND gs.Anio < v_anio_actual;
    SET p_asignaciones = ROW_COUNT();
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 6.6 Asistencia
--     Presente/Tarde: el backend llama sp_registrar_asistencia (QR o
--     manual) y la base decide el estado según la hora y la jornada.
--     Ausente: lo genera el cierre automático al llegar Jornada.Hora_fin
--     (evento ev_cerrar_asistencia → sp_cerrar_asistencia_pendiente).
-- ---------------------------------------------------------------------

DELIMITER $$

-- Registra la llegada del estudiante.
--   p_fecha_hora NULL = ahora (hora del colegio).
--   p_metodo: 'QR' o 'Manual'.
-- Estado resultante: Presente hasta Hora_inicio + Tolerancia_min, Tarde
-- después y hasta antes de Hora_fin. Fuera de esa ventana se rechaza.
-- EJEMPLO: CALL sp_registrar_asistencia(1, NULL, 'QR', NULL, 'lector-01');
DROP PROCEDURE IF EXISTS sp_registrar_asistencia$$
CREATE PROCEDURE sp_registrar_asistencia(
    IN p_id_estudiante INT,
    IN p_fecha_hora    DATETIME,
    IN p_metodo        VARCHAR(10),
    IN p_observacion   VARCHAR(255),
    IN p_usuario       VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_ahora DATETIME;
    DECLARE v_momento DATETIME;
    DECLARE v_fecha DATE;
    DECLARE v_hora TIME;
    DECLARE v_metodo VARCHAR(10);
    DECLARE v_estado_est INT DEFAULT NULL;
    DECLARE v_hist INT DEFAULT NULL;
    DECLARE v_jornada INT;
    DECLARE v_nombre_jornada VARCHAR(50);
    DECLARE v_apertura TIME;
    DECLARE v_cierre TIME;
    DECLARE v_motivo_no_lectivo VARCHAR(120);
    DECLARE v_suspendido VARCHAR(128) DEFAULT NULL;
    DECLARE v_estado INT;
    DECLARE v_existente VARCHAR(15) DEFAULT NULL;
    DECLARE v_id INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_ahora = fn_ahora();
    SET v_momento = COALESCE(p_fecha_hora, v_ahora);
    SET v_fecha = DATE(v_momento);
    SET v_hora = TIME(v_momento);
    SET v_metodo = CASE UPPER(TRIM(p_metodo))
                       WHEN 'QR' THEN 'QR'
                       WHEN 'MANUAL' THEN 'Manual'
                   END;

    IF v_metodo IS NULL THEN
        CALL prv_error('Método de registro inválido. Use QR o Manual.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario o lector que registra.');
    END IF;
    IF v_momento > DATE_ADD(v_ahora, INTERVAL 5 MINUTE) THEN
        CALL prv_error('No se puede registrar asistencia con fecha u hora futura.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_registrar_asistencia';

    SELECT Estado INTO v_estado_est FROM Estudiante
     WHERE ID_estudiante = p_id_estudiante FOR UPDATE;
    IF v_estado_est IS NULL THEN
        CALL prv_error('El estudiante indicado no existe.');
    END IF;
    IF v_estado_est <> 1 THEN
        CALL prv_error('No se puede registrar asistencia a un estudiante inactivo.');
    END IF;

    SELECT ea.Nombre_estado INTO v_existente
      FROM Asistencia a JOIN Estado_asistencia ea ON ea.ID_estado = a.ID_estado
     WHERE a.ID_estudiante = p_id_estudiante AND a.Fecha = v_fecha;
    IF v_existente IS NOT NULL THEN
        CALL prv_error(CONCAT('El estudiante ya tiene asistencia el ', v_fecha, ' (', v_existente,
                              '). Use sp_corregir_asistencia.'));
    END IF;

    SET v_hist = fn_historial_en_fecha(p_id_estudiante, v_fecha);
    IF v_hist IS NULL THEN
        CALL prv_error(CONCAT('El estudiante no tiene inscripción vigente el ', v_fecha, '.'));
    END IF;

    SELECT CONCAT(IF(Tipo = 'Justificada', 'El estudiante tiene un permiso justificado del ', 'El estudiante está suspendido del '),
                  DATE_FORMAT(Fecha_inicio, '%d/%m/%Y'), ' al ', DATE_FORMAT(Fecha_fin, '%d/%m/%Y'), '.')
      INTO v_suspendido
      FROM Suspension_estudiante
     WHERE ID_suspension = fn_suspension_en_fecha(p_id_estudiante, v_fecha);
    IF v_suspendido IS NOT NULL THEN
        CALL prv_error(v_suspendido);
    END IF;

    SELECT j.ID_jornada, j.Nombre_jornada,
           SUBTIME(j.Hora_inicio, SEC_TO_TIME(j.Anticipacion_min * 60)), j.Hora_fin
      INTO v_jornada, v_nombre_jornada, v_apertura, v_cierre
      FROM Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
      JOIN Jornada j ON j.ID_jornada = gs.ID_jornada
     WHERE h.ID_historial = v_hist;

    SET v_motivo_no_lectivo = fn_motivo_dia_no_lectivo(v_jornada, v_fecha);
    IF v_motivo_no_lectivo IS NOT NULL THEN
        CALL prv_error(CONCAT('El ', v_fecha, ' no es día lectivo (', v_nombre_jornada, '): ', v_motivo_no_lectivo, '.'));
    END IF;

    SET v_estado = fn_estado_por_hora(v_jornada, v_hora);
    IF v_estado IS NULL THEN
        CALL prv_error(CONCAT('Fuera de horario. La jornada ', v_nombre_jornada, ' registra de ',
                              TIME_FORMAT(v_apertura, '%H:%i'), ' a ', TIME_FORMAT(v_cierre, '%H:%i'), '.'));
    END IF;

    INSERT INTO Asistencia
        (ID_estudiante, ID_historial, ID_estado, Fecha, Hora, Metodo_registro, Observacion, Usuario_registro)
    VALUES
        (p_id_estudiante, v_hist, v_estado, v_fecha, v_hora, v_metodo,
         NULLIF(TRIM(p_observacion), ''), TRIM(p_usuario));

    SET v_id = LAST_INSERT_ID();

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT a.ID_asistencia, a.Fecha, a.Hora, ea.Nombre_estado AS Estado
      FROM Asistencia a JOIN Estado_asistencia ea ON ea.ID_estado = a.ID_estado
     WHERE a.ID_asistencia = v_id;
END$$

-- Corrige una asistencia existente (también de estudiantes inactivos).
--   p_hora NULL  → Ausente.
--   p_hora dada  → Presente o Tarde según la hora (misma regla que el registro).
-- Queda constancia de quién corrigió, cuándo y por qué. No se permite si la
-- asistencia tiene una justificación aprobada (ya quedó en Presente).
-- EJEMPLO: CALL sp_corregir_asistencia(150, '07:05:00', NULL, 'Falla del lector QR', 'admin@colegio');
DROP PROCEDURE IF EXISTS sp_corregir_asistencia$$
CREATE PROCEDURE sp_corregir_asistencia(
    IN p_id_asistencia INT,
    IN p_hora          TIME,
    IN p_observacion   VARCHAR(255),
    IN p_motivo        VARCHAR(255),
    IN p_usuario       VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_fecha DATE DEFAULT NULL;
    DECLARE v_hist INT;
    DECLARE v_jornada INT;
    DECLARE v_estado INT;
    DECLARE v_motivo VARCHAR(255);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo), '');
    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar el motivo de la corrección.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_corregir_asistencia';

    SELECT a.Fecha, a.ID_historial, gs.ID_jornada
      INTO v_fecha, v_hist, v_jornada
      FROM Asistencia a
      JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
     WHERE a.ID_asistencia = p_id_asistencia
       FOR UPDATE;

    IF v_fecha IS NULL THEN
        CALL prv_error('La asistencia indicada no existe.');
    END IF;

    -- Un día Suspendido o Justificado sale de la suspensión, no de una corrección.
    IF EXISTS (SELECT 1 FROM Asistencia WHERE ID_asistencia = p_id_asistencia AND ID_estado = 4) THEN
        CALL prv_error('Es un día de suspensión: no se corrige. Si el estudiante regresó antes, levante la suspensión.');
    END IF;
    IF EXISTS (SELECT 1 FROM Asistencia WHERE ID_asistencia = p_id_asistencia AND ID_estado = 5) THEN
        CALL prv_error('Es un día de permiso justificado: no se corrige. Si el estudiante regresó antes, levante el permiso.');
    END IF;

    -- Una justificación aprobada ya dejó la asistencia en Presente; corregirla
    -- después contradiría esa resolución.
    IF EXISTS (SELECT 1 FROM Justificacion_inasistencia
                WHERE ID_asistencia = p_id_asistencia
                  AND Estado_justificacion = 2) THEN
        CALL prv_error('La asistencia tiene una justificación aprobada; ya no se puede corregir.');
    END IF;

    IF p_hora IS NULL THEN
        SET v_estado = 3;
    ELSE
        SET v_estado = fn_estado_por_hora(v_jornada, p_hora);
        IF v_estado IS NULL THEN
            CALL prv_error('La hora indicada está fuera del horario de la jornada.');
        END IF;
    END IF;

    IF v_estado = 1 AND EXISTS (SELECT 1 FROM Justificacion_inasistencia
                                 WHERE ID_asistencia = p_id_asistencia
                                   AND Estado_justificacion = 1) THEN
        CALL prv_error('La asistencia tiene una justificación pendiente; resuélvala antes de marcarla Presente.');
    END IF;

    UPDATE Asistencia
       SET ID_estado = v_estado,
           Hora = p_hora,
           Metodo_registro = 'Manual',
           Observacion = COALESCE(NULLIF(TRIM(p_observacion), ''), Observacion),
           Usuario_correccion = TRIM(p_usuario),
           Motivo_correccion = v_motivo,
           Fecha_correccion = fn_ahora()
     WHERE ID_asistencia = p_id_asistencia;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT a.ID_asistencia, a.Fecha, a.Hora, ea.Nombre_estado AS Estado
      FROM Asistencia a JOIN Estado_asistencia ea ON ea.ID_estado = a.ID_estado
     WHERE a.ID_asistencia = p_id_asistencia;
END$$

-- Privado: genera las ausencias de una jornada en una fecha y registra el
-- cierre. Solo para estudiantes ACTIVOS con inscripción vigente ese día y
-- sin registro previo; los que tienen una suspensión vigente ese día quedan
-- Suspendido (disciplinaria) o Justificado (permiso justificado) en vez de
-- Ausente. Idempotente: volver a ejecutarlo no
-- duplica nada.
DROP PROCEDURE IF EXISTS prv_cerrar_asistencia_dia$$
CREATE PROCEDURE prv_cerrar_asistencia_dia(
    IN  p_id_jornada INT,
    IN  p_fecha      DATE,
    IN  p_usuario    VARCHAR(100),
    OUT p_generadas  INT
)
BEGIN
    SET p_generadas = 0;

    IF fn_es_dia_lectivo(p_id_jornada, p_fecha) = 1 THEN

        -- Primero los suspendidos ese día: quedan Suspendido o Justificado
        -- según el tipo, no Ausente, y no se cuentan en Ausencias_generadas.
        INSERT INTO Asistencia
            (ID_estudiante, ID_historial, ID_estado, Fecha, Hora, Metodo_registro, Observacion, Usuario_registro)
        SELECT h.ID_estudiante, h.ID_historial, IF(s.Tipo = 'Justificada', 5, 4), p_fecha, NULL, 'Sistema',
               LEFT(CONCAT(IF(s.Tipo = 'Justificada', 'Justificado: ', 'Suspendido: '), s.Comentario), 255), p_usuario
          FROM Historial_estudiante h
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
          JOIN Estudiante e     ON e.ID_estudiante = h.ID_estudiante
          JOIN Suspension_estudiante s ON s.ID_suspension = fn_suspension_en_fecha(h.ID_estudiante, p_fecha)
         WHERE gs.ID_jornada = p_id_jornada
           AND gs.Anio = YEAR(p_fecha)
           AND h.Fecha_inicio <= p_fecha
           AND (h.Fecha_fin IS NULL OR h.Fecha_fin >= p_fecha)
           AND e.Estado = 1
           AND NOT EXISTS (SELECT 1 FROM Asistencia a
                            WHERE a.ID_estudiante = h.ID_estudiante
                              AND a.Fecha = p_fecha);

        INSERT INTO Asistencia
            (ID_estudiante, ID_historial, ID_estado, Fecha, Hora, Metodo_registro, Observacion, Usuario_registro)
        SELECT h.ID_estudiante, h.ID_historial, 3, p_fecha, NULL, 'Sistema',
               'Ausencia generada al cierre de la jornada.', p_usuario
          FROM Historial_estudiante h
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
          JOIN Estudiante e     ON e.ID_estudiante = h.ID_estudiante
         WHERE gs.ID_jornada = p_id_jornada
           AND gs.Anio = YEAR(p_fecha)
           AND h.Fecha_inicio <= p_fecha
           AND (h.Fecha_fin IS NULL OR h.Fecha_fin >= p_fecha)
           AND e.Estado = 1
           AND NOT EXISTS (SELECT 1 FROM Asistencia a
                            WHERE a.ID_estudiante = h.ID_estudiante
                              AND a.Fecha = p_fecha);

        SET p_generadas = ROW_COUNT();

        INSERT INTO Cierre_asistencia (ID_jornada, Fecha, Ausencias_generadas, Usuario_cierre, Fecha_cierre)
        SELECT * FROM (SELECT p_id_jornada AS n_jornada, p_fecha AS n_fecha, p_generadas AS n_generadas,
                              p_usuario AS n_usuario, fn_ahora() AS n_momento) AS nuevo
        ON DUPLICATE KEY UPDATE
            Ausencias_generadas = Cierre_asistencia.Ausencias_generadas + nuevo.n_generadas,
            Usuario_cierre      = nuevo.n_usuario,
            Fecha_cierre        = nuevo.n_momento;
    END IF;
END$$

-- Cierre manual de un día (p. ej. un día lectivo pasado que quedó sin
-- cierre). Al anular un feriado o suspensión no hace falta llamarlo:
-- sp_anular_dia_no_laborable ya cierra el día si corresponde.
-- Si la fecha es hoy, la jornada debe haber terminado.
-- EJEMPLO: CALL sp_cerrar_asistencia_dia(1, '2026-03-02', 'admin@colegio');
DROP PROCEDURE IF EXISTS sp_cerrar_asistencia_dia$$
CREATE PROCEDURE sp_cerrar_asistencia_dia(
    IN p_id_jornada INT,
    IN p_fecha      DATE,
    IN p_usuario    VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_hora_fin TIME DEFAULT NULL;
    DECLARE v_motivo VARCHAR(120);
    DECLARE v_generadas INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    IF p_fecha IS NULL THEN
        CALL prv_error('La fecha es obligatoria.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;

    SELECT Hora_fin INTO v_hora_fin FROM Jornada WHERE ID_jornada = p_id_jornada;
    IF v_hora_fin IS NULL THEN
        CALL prv_error('La jornada indicada no existe.');
    END IF;
    IF p_fecha > fn_hoy() OR (p_fecha = fn_hoy() AND TIME(fn_ahora()) < v_hora_fin) THEN
        CALL prv_error('No se puede cerrar un día cuya jornada aún no termina.');
    END IF;

    SET v_motivo = fn_motivo_dia_no_lectivo(p_id_jornada, p_fecha);
    IF v_motivo IS NOT NULL THEN
        CALL prv_error(CONCAT('El ', p_fecha, ' no es día lectivo: ', v_motivo, '.'));
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_cerrar_asistencia_dia';

    CALL prv_cerrar_asistencia_dia(p_id_jornada, p_fecha, TRIM(p_usuario), v_generadas);

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p_id_jornada AS ID_jornada, p_fecha AS Fecha, v_generadas AS Ausencias_generadas;
END$$

-- Lo ejecuta el evento ev_cerrar_asistencia cada minuto. Para cada jornada
-- cierra los días lectivos del año en curso que ya terminaron y no tienen
-- cierre (incluye días atrasados si el servidor estuvo apagado). Cada día
-- se cierra en su propia transacción; si una jornada falla, se revierte
-- solo ese día, se siguen procesando las demás y al final se relanza el
-- primer error para que quede en el log del servidor.
DROP PROCEDURE IF EXISTS sp_cerrar_asistencia_pendiente$$
CREATE PROCEDURE sp_cerrar_asistencia_pendiente()
BEGIN
    DECLARE v_fin_cursor TINYINT DEFAULT 0;
    DECLARE v_jornada INT;
    DECLARE v_hora_fin TIME;
    DECLARE v_hoy DATE;
    DECLARE v_hora_actual TIME;
    DECLARE v_desde DATE;
    DECLARE v_hasta DATE;
    DECLARE v_dia DATE;
    DECLARE v_generadas INT;
    DECLARE v_primer_error VARCHAR(128) DEFAULT NULL;

    DECLARE cur_jornadas CURSOR FOR
        SELECT ID_jornada, Hora_fin FROM Jornada ORDER BY ID_jornada;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_fin_cursor = 1;

    CALL prv_validar_sin_transaccion();

    SET v_hoy = fn_hoy();
    SET v_hora_actual = TIME(fn_ahora());

    OPEN cur_jornadas;
    lazo_jornadas: LOOP
        FETCH cur_jornadas INTO v_jornada, v_hora_fin;
        IF v_fin_cursor = 1 THEN
            LEAVE lazo_jornadas;
        END IF;

        -- Rango a revisar: desde el día siguiente al último cierre del año
        -- (o el inicio del bimestre 1) hasta hoy/ayer, sin pasar del fin
        -- del bimestre 4.
        SELECT MIN(pj.Fecha_inicio), MAX(pj.Fecha_fin) INTO v_desde, v_hasta
          FROM Periodo_jornada pj
          JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
         WHERE p.Anio = YEAR(v_hoy) AND pj.ID_jornada = v_jornada;

        IF v_desde IS NOT NULL THEN
            SET v_desde = GREATEST(v_desde,
                COALESCE((SELECT DATE_ADD(MAX(Fecha), INTERVAL 1 DAY) FROM Cierre_asistencia
                           WHERE ID_jornada = v_jornada AND Fecha >= MAKEDATE(YEAR(v_hoy), 1)),
                         v_desde));
            SET v_hasta = LEAST(v_hasta,
                                IF(v_hora_actual >= v_hora_fin, v_hoy, DATE_SUB(v_hoy, INTERVAL 1 DAY)));
            SET v_dia = v_desde;

            bloque_jornada: BEGIN
                DECLARE v_tx TINYINT DEFAULT 0;
                DECLARE EXIT HANDLER FOR SQLEXCEPTION
                BEGIN
                    GET DIAGNOSTICS CONDITION 1 @asistencia_qr_error = MESSAGE_TEXT;
                    IF v_tx = 1 THEN ROLLBACK; END IF;
                    SET @asistencia_qr_contexto = NULL;
                    IF v_primer_error IS NULL THEN
                        SET v_primer_error = LEFT(CONCAT('Cierre jornada ', v_jornada, ' ', v_dia, ': ',
                                                         @asistencia_qr_error), 128);
                    END IF;
                END;

                WHILE v_dia <= v_hasta DO
                    IF fn_es_dia_lectivo(v_jornada, v_dia) = 1
                       AND NOT EXISTS (SELECT 1 FROM Cierre_asistencia
                                        WHERE ID_jornada = v_jornada AND Fecha = v_dia) THEN
                        START TRANSACTION;
                        SET v_tx = 1;
                        SET @asistencia_qr_contexto = 'sp_cerrar_asistencia_pendiente';
                        CALL prv_cerrar_asistencia_dia(v_jornada, v_dia, 'SISTEMA', v_generadas);
                        COMMIT;
                        SET v_tx = 0;
                        SET @asistencia_qr_contexto = NULL;
                    END IF;
                    SET v_dia = DATE_ADD(v_dia, INTERVAL 1 DAY);
                END WHILE;
            END bloque_jornada;
        END IF;
    END LOOP;
    CLOSE cur_jornadas;

    IF v_primer_error IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_primer_error;
    END IF;
END$$


-- ---------------------------------------------------------------------
-- 6.7 Justificaciones de inasistencia
--     Toda justificación nace Pendiente; solo un administrador la aprueba
--     o rechaza. Solo se justifican Ausencias o llegadas Tarde. Máximo una
--     justificación no rechazada por asistencia. Al aprobarse, la
--     asistencia pasa a Presente (sp_resolver_justificacion).
-- ---------------------------------------------------------------------

-- EJEMPLO: CALL sp_solicitar_justificacion(150, 'Cita médica', 'Consulta en IGSS', 'https://.../constancia.pdf', 'madre@familia');
DROP PROCEDURE IF EXISTS sp_solicitar_justificacion$$
CREATE PROCEDURE sp_solicitar_justificacion(
    IN p_id_asistencia INT,
    IN p_tipo          VARCHAR(50),
    IN p_descripcion   TEXT,
    IN p_documento_url VARCHAR(500),
    IN p_usuario       VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_estado INT DEFAULT NULL;
    DECLARE v_id INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    IF p_tipo IS NULL OR CHAR_LENGTH(TRIM(p_tipo)) = 0 THEN
        CALL prv_error('El tipo de justificación es obligatorio.');
    END IF;
    IF p_descripcion IS NULL OR CHAR_LENGTH(TRIM(p_descripcion)) = 0 THEN
        CALL prv_error('La descripción de la justificación es obligatoria.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar quién solicita la justificación.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_solicitar_justificacion';

    SELECT ID_estado INTO v_estado FROM Asistencia
     WHERE ID_asistencia = p_id_asistencia FOR UPDATE;
    IF v_estado IS NULL THEN
        CALL prv_error('La asistencia indicada no existe.');
    END IF;
    IF v_estado IN (1, 4, 5) THEN
        CALL prv_error('Solo se pueden justificar ausencias o llegadas tarde.');
    END IF;
    IF EXISTS (SELECT 1 FROM Justificacion_inasistencia
                WHERE ID_asistencia = p_id_asistencia AND Estado_justificacion IN (1, 2)) THEN
        CALL prv_error('La asistencia ya tiene una justificación pendiente o aprobada.');
    END IF;

    INSERT INTO Justificacion_inasistencia
        (ID_asistencia, Tipo_justificacion, Descripcion, Documento_respaldo_url, Usuario_solicitante)
    VALUES
        (p_id_asistencia, TRIM(p_tipo), TRIM(p_descripcion),
         NULLIF(TRIM(p_documento_url), ''), TRIM(p_usuario));

    SET v_id = LAST_INSERT_ID();

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT v_id AS ID_justificacion, 'Pendiente' AS Estado;
END$$

-- Aprueba (p_aprobar = 1) o rechaza (p_aprobar = 0) una justificación
-- pendiente. El rechazo exige comentario.
-- Al aprobar, la asistencia pasa a Presente en la misma transacción:
--   * Tarde   → Presente, conserva la hora real de llegada;
--   * Ausente → Presente, con la hora de inicio de la jornada (Hora no
--     puede quedar NULL en un Presente) y método 'Manual' ('Sistema' es
--     solo para ausencias generadas).
-- El cambio queda en los campos de corrección con el estado anterior.
-- Después de aprobada, la asistencia ya no se puede corregir.
-- EJEMPLO: CALL sp_resolver_justificacion(7, 1, 'Constancia válida', 'direccion@colegio');
DROP PROCEDURE IF EXISTS sp_resolver_justificacion$$
CREATE PROCEDURE sp_resolver_justificacion(
    IN p_id_justificacion INT,
    IN p_aprobar          TINYINT,
    IN p_comentario       VARCHAR(255),
    IN p_usuario          VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_estado INT DEFAULT NULL;
    DECLARE v_estado_asistencia INT;
    DECLARE v_id_asistencia INT;
    DECLARE v_hora_inicio TIME;
    DECLARE v_comentario VARCHAR(255);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_comentario = NULLIF(TRIM(p_comentario), '');

    IF p_aprobar IS NULL OR p_aprobar NOT IN (0, 1) THEN
        CALL prv_error('Indique 1 para aprobar o 0 para rechazar.');
    END IF;
    IF p_aprobar = 0 AND v_comentario IS NULL THEN
        CALL prv_error('Debe indicar el motivo del rechazo.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario que resuelve.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_resolver_justificacion';

    SELECT j.Estado_justificacion, a.ID_estado, a.ID_asistencia
      INTO v_estado, v_estado_asistencia, v_id_asistencia
      FROM Justificacion_inasistencia j
      JOIN Asistencia a ON a.ID_asistencia = j.ID_asistencia
     WHERE j.ID_justificacion = p_id_justificacion
       FOR UPDATE;

    IF v_estado IS NULL THEN
        CALL prv_error('La justificación indicada no existe.');
    END IF;
    IF v_estado <> 1 THEN
        CALL prv_error('La justificación ya fue resuelta.');
    END IF;
    IF p_aprobar = 1 AND v_estado_asistencia = 1 THEN
        CALL prv_error('La asistencia fue corregida a Presente; ya no hay inasistencia que aprobar.');
    END IF;

    -- Primero la justificación: el trigger de Asistencia acepta un Presente
    -- fuera de horario solo si ya existe la justificación aprobada.
    UPDATE Justificacion_inasistencia
       SET Estado_justificacion  = IF(p_aprobar = 1, 2, 3),
           Usuario_resolucion    = TRIM(p_usuario),
           Fecha_resolucion      = fn_ahora(),
           Comentario_resolucion = v_comentario
     WHERE ID_justificacion = p_id_justificacion;

    IF p_aprobar = 1 THEN
        SELECT jo.Hora_inicio INTO v_hora_inicio
          FROM Asistencia a
          JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
          JOIN Grado_seccion gs       ON gs.ID_gradoseccion = h.ID_gradoseccion
          JOIN Jornada jo             ON jo.ID_jornada = gs.ID_jornada
         WHERE a.ID_asistencia = v_id_asistencia;

        UPDATE Asistencia
           SET ID_estado          = 1,
               Hora               = IF(v_estado_asistencia = 3, v_hora_inicio, Hora),
               Metodo_registro    = IF(Metodo_registro = 'Sistema', 'Manual', Metodo_registro),
               Usuario_correccion = TRIM(p_usuario),
               Fecha_correccion   = fn_ahora(),
               Motivo_correccion  = CONCAT('Justificación aprobada #', p_id_justificacion,
                                           ' (antes: ', IF(v_estado_asistencia = 3, 'Ausente', 'Tarde'), ')')
         WHERE ID_asistencia = v_id_asistencia;
    END IF;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p_id_justificacion AS ID_justificacion,
           IF(p_aprobar = 1, 'Aprobada', 'Rechazada') AS Estado,
           v_id_asistencia AS ID_asistencia,
           ea.Nombre_estado AS Estado_asistencia
      FROM Asistencia a JOIN Estado_asistencia ea ON ea.ID_estado = a.ID_estado
     WHERE a.ID_asistencia = v_id_asistencia;
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 6.8 Control actitudinal
--     Flujo: sp_solicitar_incidencia_actitudinal crea una SOLICITUD
--     Pendiente (no cambia puntos). sp_resolver_incidencia_actitudinal la
--     aprueba o rechaza; solo al aprobar se registra la bitácora y se
--     actualiza el punteo, en la misma transacción.
-- ---------------------------------------------------------------------

DELIMITER $$

-- Privado: devuelve la fila de punteo del estudiante en el bimestre y la
-- crea con 10 puntos si no existe.
DROP PROCEDURE IF EXISTS prv_asegurar_actitudinal$$
CREATE PROCEDURE prv_asegurar_actitudinal(
    IN  p_id_estudiante  INT,
    IN  p_id_periodo     INT,
    OUT p_id_actitudinal INT
)
BEGIN
    SET p_id_actitudinal = NULL;

    SELECT ID_actitudinal INTO p_id_actitudinal
      FROM Actitudinal_est
     WHERE ID_estudiante = p_id_estudiante AND ID_periodo = p_id_periodo;

    IF p_id_actitudinal IS NULL THEN
        INSERT INTO Actitudinal_est (ID_estudiante, ID_periodo, Punteo_actual)
        VALUES (p_id_estudiante, p_id_periodo, 10.00);
        SET p_id_actitudinal = LAST_INSERT_ID();
    END IF;
END$$

-- Privado: crea la fila de 10 puntos para cada estudiante que estuvo
-- inscrito durante el bimestre (según el calendario de su jornada).
-- p_id_periodo NULL = todos los bimestres del año en curso que ya iniciaron.
DROP PROCEDURE IF EXISTS prv_inicializar_actitudinal$$
CREATE PROCEDURE prv_inicializar_actitudinal(IN p_id_periodo INT, OUT p_creadas INT)
BEGIN
    DECLARE v_hoy DATE;
    SET v_hoy = fn_hoy();

    INSERT INTO Actitudinal_est (ID_estudiante, ID_periodo, Punteo_actual)
    SELECT DISTINCT h.ID_estudiante, pj.ID_periodo, 10.00
      FROM Historial_estudiante h
      JOIN Grado_seccion gs   ON gs.ID_gradoseccion = h.ID_gradoseccion
      JOIN Periodo_jornada pj ON pj.ID_jornada = gs.ID_jornada
      JOIN Periodo_acad p     ON p.ID_periodo = pj.ID_periodo AND p.Anio = gs.Anio
     WHERE pj.Fecha_inicio IS NOT NULL
       AND ((p_id_periodo IS NOT NULL AND pj.ID_periodo = p_id_periodo)
            OR (p_id_periodo IS NULL AND p.Anio = YEAR(v_hoy) AND pj.Fecha_inicio <= v_hoy))
       AND h.Fecha_inicio <= pj.Fecha_fin
       AND COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio)) >= pj.Fecha_inicio
       AND NOT EXISTS (SELECT 1 FROM Actitudinal_est a
                        WHERE a.ID_estudiante = h.ID_estudiante
                          AND a.ID_periodo = pj.ID_periodo);

    SET p_creadas = ROW_COUNT();
END$$

-- Inicializa con 10 puntos el bimestre indicado para todos sus estudiantes.
-- (El mantenimiento horario ya lo hace para los bimestres en curso.)
-- EJEMPLO: CALL sp_inicializar_actitudinal_periodo(5);
DROP PROCEDURE IF EXISTS sp_inicializar_actitudinal_periodo$$
CREATE PROCEDURE sp_inicializar_actitudinal_periodo(IN p_id_periodo INT)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_creadas INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    IF p_id_periodo IS NULL OR NOT EXISTS (SELECT 1 FROM Periodo_acad WHERE ID_periodo = p_id_periodo) THEN
        CALL prv_error('El bimestre indicado no existe.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_inicializar_actitudinal_periodo';

    CALL prv_inicializar_actitudinal(p_id_periodo, v_creadas);

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT p_id_periodo AS ID_periodo, v_creadas AS Filas_creadas;
END$$

-- Registra una solicitud de cambio de punteo (queda Pendiente).
--   p_puntos NULL: se usan los puntos fijos de la categoría (si
--   Puntos_min = Puntos_max); si la categoría admite un rango, es obligatorio.
-- El bimestre se deduce de la fecha y la jornada del estudiante ese día.
-- EJEMPLO: CALL sp_solicitar_incidencia_actitudinal(1, 3, 0.50, '2026-03-04', 'Uso de celular en clase', 'docente@colegio');
DROP PROCEDURE IF EXISTS sp_solicitar_incidencia_actitudinal$$
CREATE PROCEDURE sp_solicitar_incidencia_actitudinal(
    IN p_id_estudiante    INT,
    IN p_id_categoria     INT,
    IN p_puntos           DECIMAL(4,2),
    IN p_fecha_incidencia DATE,
    IN p_descripcion      VARCHAR(500),
    IN p_usuario          VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_estado_est INT DEFAULT NULL;
    DECLARE v_estado_cat INT DEFAULT NULL;
    DECLARE v_min DECIMAL(4,2);
    DECLARE v_max DECIMAL(4,2);
    DECLARE v_puntos DECIMAL(4,2);
    DECLARE v_hist INT;
    DECLARE v_jornada INT;
    DECLARE v_periodo INT;
    DECLARE v_id INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    IF p_fecha_incidencia IS NULL THEN
        CALL prv_error('La fecha de la incidencia es obligatoria.');
    END IF;
    IF p_fecha_incidencia > fn_hoy() THEN
        CALL prv_error('La fecha de la incidencia no puede ser futura.');
    END IF;
    IF p_descripcion IS NULL OR CHAR_LENGTH(TRIM(p_descripcion)) = 0 THEN
        CALL prv_error('La descripción de la incidencia es obligatoria.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario que registra la solicitud.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_solicitar_incidencia_actitudinal';

    SELECT Estado INTO v_estado_est FROM Estudiante
     WHERE ID_estudiante = p_id_estudiante FOR UPDATE;
    IF v_estado_est IS NULL THEN
        CALL prv_error('El estudiante indicado no existe.');
    END IF;
    IF v_estado_est <> 1 THEN
        CALL prv_error('El estudiante está inactivo.');
    END IF;

    SELECT Estado, Puntos_min, Puntos_max INTO v_estado_cat, v_min, v_max
      FROM Categoria_incidencia_actitudinal WHERE ID_categoria = p_id_categoria;
    IF v_estado_cat IS NULL THEN
        CALL prv_error('La categoría indicada no existe.');
    END IF;
    IF v_estado_cat <> 1 THEN
        CALL prv_error('La categoría indicada está inactiva.');
    END IF;

    SET v_puntos = COALESCE(p_puntos, IF(v_min = v_max, v_min, NULL));
    IF v_puntos IS NULL THEN
        CALL prv_error(CONCAT('Indique los puntos: la categoría admite de ', v_min, ' a ', v_max, '.'));
    END IF;
    IF v_puntos < v_min OR v_puntos > v_max THEN
        CALL prv_error(CONCAT('Puntos fuera del rango de la categoría (', v_min, ' a ', v_max, ').'));
    END IF;

    SET v_hist = fn_historial_en_fecha(p_id_estudiante, p_fecha_incidencia);
    IF v_hist IS NULL THEN
        CALL prv_error('El estudiante no tenía inscripción vigente en la fecha de la incidencia.');
    END IF;

    SELECT gs.ID_jornada INTO v_jornada
      FROM Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
     WHERE h.ID_historial = v_hist;

    SET v_periodo = fn_periodo_de_fecha(v_jornada, p_fecha_incidencia);
    IF v_periodo IS NULL THEN
        CALL prv_error('La fecha de la incidencia no pertenece a un bimestre configurado de su jornada.');
    END IF;

    INSERT INTO Solicitud_actitudinal
        (ID_estudiante, ID_historial, ID_periodo, ID_categoria, Puntos, Fecha_incidencia,
         Descripcion, Usuario_solicitante, Fecha_solicitud)
    VALUES
        (p_id_estudiante, v_hist, v_periodo, p_id_categoria, v_puntos, p_fecha_incidencia,
         TRIM(p_descripcion), TRIM(p_usuario), fn_ahora());

    SET v_id = LAST_INSERT_ID();

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT v_id AS ID_solicitud, 'Pendiente' AS Estado, v_puntos AS Puntos;
END$$

-- Aprueba (p_aprobar = 1) o rechaza (p_aprobar = 0) una solicitud.
-- Al aprobar, en una sola transacción: crea el punteo del bimestre con 10
-- si no existía, registra la bitácora y actualiza el punteo. Si el
-- resultado quedara fuera de 0..10 la aprobación se rechaza (no se trunca).
-- El rechazo exige comentario.
-- EJEMPLO: CALL sp_resolver_incidencia_actitudinal(12, 1, 'Se notificó a los padres', 'direccion@colegio');
DROP PROCEDURE IF EXISTS sp_resolver_incidencia_actitudinal$$
CREATE PROCEDURE sp_resolver_incidencia_actitudinal(
    IN p_id_solicitud INT,
    IN p_aprobar      TINYINT,
    IN p_comentario   VARCHAR(255),
    IN p_usuario      VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_estado INT DEFAULT NULL;
    DECLARE v_estudiante INT;
    DECLARE v_periodo INT;
    DECLARE v_puntos DECIMAL(4,2);
    DECLARE v_descripcion VARCHAR(500);
    DECLARE v_tipo VARCHAR(5);
    DECLARE v_actitudinal INT;
    DECLARE v_anterior DECIMAL(4,2);
    DECLARE v_nuevo DECIMAL(5,2);
    DECLARE v_comentario VARCHAR(255);
    DECLARE v_ahora DATETIME;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_comentario = NULLIF(TRIM(p_comentario), '');

    IF p_aprobar IS NULL OR p_aprobar NOT IN (0, 1) THEN
        CALL prv_error('Indique 1 para aprobar o 0 para rechazar.');
    END IF;
    IF p_aprobar = 0 AND v_comentario IS NULL THEN
        CALL prv_error('Debe indicar el motivo del rechazo.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario que resuelve.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_resolver_incidencia_actitudinal';
    SET v_ahora = fn_ahora();

    SELECT s.Estado_solicitud, s.ID_estudiante, s.ID_periodo, s.Puntos, s.Descripcion, c.Tipo_movimiento
      INTO v_estado, v_estudiante, v_periodo, v_puntos, v_descripcion, v_tipo
      FROM Solicitud_actitudinal s
      JOIN Categoria_incidencia_actitudinal c ON c.ID_categoria = s.ID_categoria
     WHERE s.ID_solicitud = p_id_solicitud
       FOR UPDATE;

    IF v_estado IS NULL THEN
        CALL prv_error('La solicitud indicada no existe.');
    END IF;
    IF v_estado <> 1 THEN
        CALL prv_error('La solicitud ya fue resuelta.');
    END IF;

    IF p_aprobar = 0 THEN
        UPDATE Solicitud_actitudinal
           SET Estado_solicitud = 3,
               Usuario_resolucion = TRIM(p_usuario),
               Fecha_resolucion = v_ahora,
               Comentario_resolucion = v_comentario
         WHERE ID_solicitud = p_id_solicitud;
    ELSE
        -- Bloquea al estudiante y su punteo del bimestre.
        SELECT ID_estudiante INTO v_estudiante FROM Estudiante
         WHERE ID_estudiante = v_estudiante FOR UPDATE;

        CALL prv_asegurar_actitudinal(v_estudiante, v_periodo, v_actitudinal);

        SELECT Punteo_actual INTO v_anterior FROM Actitudinal_est
         WHERE ID_actitudinal = v_actitudinal FOR UPDATE;

        SET v_nuevo = v_anterior + IF(v_tipo = 'SUMA', v_puntos, -v_puntos);

        IF v_nuevo > 10 THEN
            CALL prv_error(CONCAT('La suma excede 10 puntos (punteo actual ', v_anterior,
                                  '). Rechace la solicitud y registre una con menos puntos.'));
        END IF;
        IF v_nuevo < 0 THEN
            CALL prv_error(CONCAT('La resta deja el punteo bajo 0 (punteo actual ', v_anterior,
                                  '). Rechace la solicitud y registre una con menos puntos.'));
        END IF;

        UPDATE Solicitud_actitudinal
           SET Estado_solicitud = 2,
               Usuario_resolucion = TRIM(p_usuario),
               Fecha_resolucion = v_ahora,
               Comentario_resolucion = v_comentario
         WHERE ID_solicitud = p_id_solicitud;

        INSERT INTO Bitacora_actitudinal
            (ID_actitudinal, ID_solicitud, Tipo_movimiento, Puntos, Punteo_anterior, Punteo_nuevo,
             Comentario, Usuario_responsable, Fecha_movimiento)
        VALUES
            (v_actitudinal, p_id_solicitud, v_tipo, v_puntos, v_anterior, v_nuevo,
             COALESCE(v_comentario, v_descripcion), TRIM(p_usuario), v_ahora);

        UPDATE Actitudinal_est SET Punteo_actual = v_nuevo
         WHERE ID_actitudinal = v_actitudinal;
    END IF;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT s.ID_solicitud,
           CASE s.Estado_solicitud WHEN 2 THEN 'Aprobada' ELSE 'Rechazada' END AS Estado,
           a.Punteo_actual
      FROM Solicitud_actitudinal s
      LEFT JOIN Actitudinal_est a ON a.ID_estudiante = s.ID_estudiante AND a.ID_periodo = s.ID_periodo
     WHERE s.ID_solicitud = p_id_solicitud;
END$$


-- ---------------------------------------------------------------------
-- 6.9 Mantenimiento programado
-- ---------------------------------------------------------------------

-- Lo ejecuta el evento ev_mantenimiento cada hora (idempotente):
--   1. Cierra al 31/12 inscripciones y asignaciones abiertas de años
--      anteriores (fin de ciclo escolar).
--   2. Sincroniza el estado almacenado de las asignaciones docentes.
--   3. Crea el punteo de 10 de los bimestres ya iniciados del año.
DROP PROCEDURE IF EXISTS sp_mantenimiento$$
CREATE PROCEDURE sp_mantenimiento()
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_historiales INT DEFAULT 0;
    DECLARE v_asignaciones_cerradas INT DEFAULT 0;
    DECLARE v_asignaciones_sync INT DEFAULT 0;
    DECLARE v_actitudinales INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_mantenimiento';

    CALL prv_cerrar_ciclos_anteriores(v_historiales, v_asignaciones_cerradas);
    CALL prv_sincronizar_asignaciones(v_asignaciones_sync);
    CALL prv_inicializar_actitudinal(NULL, v_actitudinales);

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT v_historiales AS Historiales_cerrados,
           v_asignaciones_cerradas AS Asignaciones_cerradas,
           v_asignaciones_sync AS Asignaciones_sincronizadas,
           v_actitudinales AS Punteos_creados;
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 6.10 Auditoría de consistencia
--      CALL sp_auditoria_consistencia();  → una fila por control.
--      Hallazgos = 0 significa que la regla se cumple. Útil después de
--      cargas masivas o si alguna vez se desactivaron FOREIGN_KEY_CHECKS.
-- ---------------------------------------------------------------------

DELIMITER $$

DROP PROCEDURE IF EXISTS sp_auditoria_consistencia$$
CREATE PROCEDURE sp_auditoria_consistencia()
    READS SQL DATA
BEGIN
    DECLARE v_hoy DATE;
    SET v_hoy = fn_hoy();

    SELECT Control, Hallazgos, IF(Hallazgos = 0, 'OK', 'REVISAR') AS Resultado
    FROM (
        SELECT '01 Estudiantes duplicados por código' AS Control, COUNT(*) AS Hallazgos
          FROM (SELECT LOWER(TRIM(Codigo_personal)) FROM Estudiante
                 GROUP BY LOWER(TRIM(Codigo_personal)) HAVING COUNT(*) > 1) x
        UNION ALL
        SELECT '02 Posibles estudiantes duplicados (mismo nombre y apellido)', COUNT(*)
          FROM (SELECT LOWER(TRIM(Nombre)), LOWER(TRIM(Apellido)) FROM Estudiante
                 GROUP BY LOWER(TRIM(Nombre)), LOWER(TRIM(Apellido)) HAVING COUNT(*) > 1) x
        UNION ALL
        SELECT '03 Docentes duplicados por código', COUNT(*)
          FROM (SELECT LOWER(TRIM(Codigo_docente)) FROM Docente_guia
                 GROUP BY LOWER(TRIM(Codigo_docente)) HAVING COUNT(*) > 1) x
        UNION ALL
        SELECT '04 Años sin exactamente 4 bimestres', COUNT(*)
          FROM (SELECT c.Anio FROM Ciclo_escolar c LEFT JOIN Periodo_acad p ON p.Anio = c.Anio
                 GROUP BY c.Anio HAVING COUNT(p.ID_periodo) <> 4) x
        UNION ALL
        SELECT '05 Bimestres sin fila por jornada', COUNT(*)
          FROM Periodo_acad p CROSS JOIN Jornada j
         WHERE NOT EXISTS (SELECT 1 FROM Periodo_jornada pj
                            WHERE pj.ID_periodo = p.ID_periodo AND pj.ID_jornada = j.ID_jornada)
        UNION ALL
        SELECT '06 Jornadas con bimestres parcialmente configurados', COUNT(*)
          FROM (SELECT p.Anio, pj.ID_jornada FROM Periodo_jornada pj
                  JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
                 GROUP BY p.Anio, pj.ID_jornada
                HAVING SUM(pj.Fecha_inicio IS NULL) BETWEEN 1 AND 3) x
        UNION ALL
        SELECT '07 Bimestres traslapados o con días vacíos', COUNT(*)
          FROM Periodo_jornada a
          JOIN Periodo_acad pa ON pa.ID_periodo = a.ID_periodo
          JOIN Periodo_acad pb ON pb.Anio = pa.Anio AND pb.Unidad = pa.Unidad + 1
          JOIN Periodo_jornada b ON b.ID_periodo = pb.ID_periodo AND b.ID_jornada = a.ID_jornada
         WHERE a.Fecha_fin IS NOT NULL AND b.Fecha_inicio IS NOT NULL
           AND b.Fecha_inicio <> DATE_ADD(a.Fecha_fin, INTERVAL 1 DAY)
        UNION ALL
        SELECT '08 Bimestres con fechas fuera de su año', COUNT(*)
          FROM Periodo_jornada pj JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
         WHERE pj.Fecha_inicio IS NOT NULL
           AND (YEAR(pj.Fecha_inicio) <> p.Anio OR YEAR(pj.Fecha_fin) <> p.Anio)
        UNION ALL
        SELECT '09 Jornadas sin días hábiles activos', COUNT(*)
          FROM Jornada j
         WHERE NOT EXISTS (SELECT 1 FROM Jornada_dia d WHERE d.ID_jornada = j.ID_jornada AND d.Activo = 1)
        UNION ALL
        SELECT '10 Jornadas sin horario válido', COUNT(*)
          FROM Jornada WHERE Hora_inicio IS NULL OR Hora_fin IS NULL OR Hora_fin <= Hora_inicio
        UNION ALL
        SELECT '11 Feriados o suspensiones duplicados', COUNT(*)
          FROM (SELECT ID_jornada, Fecha FROM Dia_no_laborable_jornada
                 GROUP BY ID_jornada, Fecha HAVING COUNT(*) > 1) x
        UNION ALL
        SELECT '12 Docentes inactivos con asignaciones vigentes o programadas', COUNT(*)
          FROM Asignacion_docente a
          JOIN Docente_guia d ON d.ID_docente = a.ID_docente
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = a.ID_gradoseccion
         WHERE d.Estado = 2 AND a.Estado <> 4
           AND COALESCE(a.Fecha_fin, fn_fin_anio(gs.Anio)) >= v_hoy
        UNION ALL
        SELECT '13 Secciones con asignaciones docentes traslapadas', COUNT(*)
          FROM Asignacion_docente a1
          JOIN Asignacion_docente a2 ON a2.ID_gradoseccion = a1.ID_gradoseccion
                                    AND a2.ID_asignacion > a1.ID_asignacion
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = a1.ID_gradoseccion
         WHERE a1.Estado <> 4 AND a2.Estado <> 4
           AND a1.Fecha_inicio <= COALESCE(a2.Fecha_fin, fn_fin_anio(gs.Anio))
           AND a2.Fecha_inicio <= COALESCE(a1.Fecha_fin, fn_fin_anio(gs.Anio))
        UNION ALL
        SELECT '14 Asignaciones con estado desincronizado de sus fechas', COUNT(*)
          FROM Asignacion_docente a JOIN Grado_seccion gs ON gs.ID_gradoseccion = a.ID_gradoseccion
         WHERE a.Estado <> fn_estado_asignacion(a.Fecha_inicio, a.Fecha_fin, gs.Anio, a.Estado, v_hoy)
        UNION ALL
        SELECT '15 Asignaciones fuera del año de su sección', COUNT(*)
          FROM Asignacion_docente a JOIN Grado_seccion gs ON gs.ID_gradoseccion = a.ID_gradoseccion
         WHERE YEAR(a.Fecha_inicio) <> gs.Anio OR (a.Fecha_fin IS NOT NULL AND YEAR(a.Fecha_fin) <> gs.Anio)
        UNION ALL
        SELECT '16 Estudiantes con inscripciones traslapadas', COUNT(*)
          FROM Historial_estudiante h1
          JOIN Grado_seccion g1 ON g1.ID_gradoseccion = h1.ID_gradoseccion
          JOIN Historial_estudiante h2 ON h2.ID_estudiante = h1.ID_estudiante
                                      AND h2.ID_historial > h1.ID_historial
          JOIN Grado_seccion g2 ON g2.ID_gradoseccion = h2.ID_gradoseccion
         WHERE h1.Fecha_inicio <= COALESCE(h2.Fecha_fin, fn_fin_anio(g2.Anio))
           AND h2.Fecha_inicio <= COALESCE(h1.Fecha_fin, fn_fin_anio(g1.Anio))
        UNION ALL
        SELECT '17 Estudiantes con más de una inscripción abierta', COUNT(*)
          FROM (SELECT ID_estudiante FROM Historial_estudiante WHERE Fecha_fin IS NULL
                 GROUP BY ID_estudiante HAVING COUNT(*) > 1) x
        UNION ALL
        SELECT '18 Inscripciones fuera del año de su sección', COUNT(*)
          FROM Historial_estudiante h JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
         WHERE YEAR(h.Fecha_inicio) <> gs.Anio OR (h.Fecha_fin IS NOT NULL AND YEAR(h.Fecha_fin) <> gs.Anio)
        UNION ALL
        SELECT '19 Estudiantes inactivos con inscripción abierta del año en curso', COUNT(*)
          FROM Historial_estudiante h
          JOIN Estudiante e ON e.ID_estudiante = h.ID_estudiante
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
         WHERE e.Estado = 2 AND h.Fecha_fin IS NULL AND gs.Anio >= YEAR(v_hoy)
        UNION ALL
        SELECT '20 Asistencias en días no hábiles de la jornada', COUNT(*)
          FROM Asistencia a
          JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
         WHERE NOT EXISTS (SELECT 1 FROM Jornada_dia d
                            WHERE d.ID_jornada = gs.ID_jornada AND d.Activo = 1
                              AND d.Dia_semana = WEEKDAY(a.Fecha) + 1)
        UNION ALL
        SELECT '21 Asistencias en feriados o suspensiones (registradas antes de declararlos)', COUNT(*)
          FROM Asistencia a
          JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
          JOIN Dia_no_laborable_jornada dnl ON dnl.ID_jornada = gs.ID_jornada
                                          AND dnl.Fecha = a.Fecha AND dnl.Estado = 1
        UNION ALL
        SELECT '22 Asistencias fuera de los bimestres de su jornada', COUNT(*)
          FROM Asistencia a
          JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
         -- Lo mismo que fn_periodo_de_fecha(...) IS NULL, sin llamar a la
         -- función por cada asistencia (con el índice de Periodo_jornada).
         WHERE NOT EXISTS (SELECT 1 FROM Periodo_jornada pj
                            WHERE pj.ID_jornada = gs.ID_jornada
                              AND a.Fecha BETWEEN pj.Fecha_inicio AND pj.Fecha_fin)
        UNION ALL
        SELECT '23 Asistencias incoherentes con su inscripción', COUNT(*)
          FROM Asistencia a
          JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
         WHERE h.ID_estudiante <> a.ID_estudiante
            OR a.Fecha < h.Fecha_inicio
            OR a.Fecha > COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio))
        UNION ALL
        SELECT '24 Presente/Tarde que no corresponden a la hora (horario actual)', COUNT(*)
          FROM Asistencia a
          JOIN Historial_estudiante h ON h.ID_historial = a.ID_historial
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
         WHERE a.ID_estado IN (1, 2)
           AND NOT (fn_estado_por_hora(gs.ID_jornada, a.Hora) <=> a.ID_estado)
           -- un Presente por justificación aprobada conserva otra hora
           AND NOT EXISTS (SELECT 1 FROM Justificacion_inasistencia ji
                            WHERE ji.ID_asistencia = a.ID_asistencia
                              AND ji.Estado_justificacion = 2)
        UNION ALL
        SELECT '25 Días lectivos pasados del año sin cierre de asistencia', COUNT(*)
          FROM (WITH RECURSIVE dias AS (
                    SELECT MAKEDATE(YEAR(v_hoy), 1) AS d
                    UNION ALL
                    SELECT DATE_ADD(d, INTERVAL 1 DAY) FROM dias
                     WHERE d < DATE_SUB(v_hoy, INTERVAL 1 DAY))
                SELECT j.ID_jornada, dias.d
                  FROM dias CROSS JOIN Jornada j
                 WHERE dias.d < v_hoy
                   AND fn_es_dia_lectivo(j.ID_jornada, dias.d) = 1
                   AND NOT EXISTS (SELECT 1 FROM Cierre_asistencia c
                                    WHERE c.ID_jornada = j.ID_jornada AND c.Fecha = dias.d)) x
        UNION ALL
        SELECT '26 Punteos de bimestres en que el estudiante no estuvo inscrito', COUNT(*)
          FROM Actitudinal_est a
         WHERE NOT EXISTS (SELECT 1
                             FROM Historial_estudiante h
                             JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                             JOIN Periodo_jornada pj ON pj.ID_jornada = gs.ID_jornada
                            -- la referencia a la consulta externa va en WHERE: algunas
                            -- versiones de MySQL 8.0 la rechazan dentro de ON
                            WHERE pj.ID_periodo = a.ID_periodo
                              AND h.ID_estudiante = a.ID_estudiante
                              AND pj.Fecha_inicio IS NOT NULL
                              AND h.Fecha_inicio <= pj.Fecha_fin
                              AND COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio)) >= pj.Fecha_inicio)
        UNION ALL
        SELECT '27 Punteos que no cuadran con 10 + movimientos de bitácora', COUNT(*)
          FROM Actitudinal_est a
          LEFT JOIN (SELECT ID_actitudinal,
                            SUM(CASE WHEN Tipo_movimiento = 'SUMA' THEN Puntos ELSE -Puntos END) AS Delta
                       FROM Bitacora_actitudinal GROUP BY ID_actitudinal) b
                 ON b.ID_actitudinal = a.ID_actitudinal
         WHERE a.Punteo_actual <> 10 + COALESCE(b.Delta, 0)
        UNION ALL
        SELECT '28 Bitácoras con la cadena anterior/nuevo rota', COUNT(*)
          FROM (SELECT Punteo_anterior,
                       LAG(Punteo_nuevo, 1, 10.00) OVER (PARTITION BY ID_actitudinal ORDER BY ID_bitacora) AS Previo
                  FROM Bitacora_actitudinal) x
         WHERE x.Punteo_anterior <> x.Previo
        UNION ALL
        SELECT '29 Solicitudes aprobadas sin bitácora o bitácoras sin aprobación', COUNT(*)
          FROM Solicitud_actitudinal s
          LEFT JOIN Bitacora_actitudinal b ON b.ID_solicitud = s.ID_solicitud
         WHERE (s.Estado_solicitud = 2 AND b.ID_bitacora IS NULL)
            OR (s.Estado_solicitud <> 2 AND b.ID_bitacora IS NOT NULL)
        UNION ALL
        SELECT '30 Justificaciones pendientes sobre asistencias Presente', COUNT(*)
          FROM Justificacion_inasistencia ji
          JOIN Asistencia a ON a.ID_asistencia = ji.ID_asistencia
         WHERE ji.Estado_justificacion = 1 AND a.ID_estado = 1
        UNION ALL
        SELECT '32 Justificaciones aprobadas sobre asistencias que no están en Presente', COUNT(*)
          FROM Justificacion_inasistencia ji
          JOIN Asistencia a ON a.ID_asistencia = ji.ID_asistencia
         WHERE ji.Estado_justificacion = 2 AND a.ID_estado <> 1
        UNION ALL
        SELECT '33 Días Suspendido o Justificado sin una suspensión vigente de su tipo', COUNT(*)
          FROM Asistencia a
          LEFT JOIN Suspension_estudiante s ON s.ID_suspension = fn_suspension_en_fecha(a.ID_estudiante, a.Fecha)
         WHERE a.ID_estado IN (4, 5)
           AND (s.ID_suspension IS NULL OR s.Tipo <> IF(a.ID_estado = 5, 'Justificada', 'Disciplinaria'))
        UNION ALL
        SELECT '34 Suspensiones vigentes traslapadas', COUNT(*)
          FROM Suspension_estudiante a
          JOIN Suspension_estudiante b ON b.ID_estudiante = a.ID_estudiante
                                      AND b.ID_suspension > a.ID_suspension
         WHERE a.Estado = 1 AND b.Estado = 1
           AND a.Fecha_inicio <= b.Fecha_fin AND b.Fecha_inicio <= a.Fecha_fin
        UNION ALL
        SELECT '35 Ausencias generadas en días de suspensión', COUNT(*)
          FROM Asistencia a
          JOIN Suspension_estudiante s ON s.ID_estudiante = a.ID_estudiante AND s.Estado = 1
                                      AND a.Fecha BETWEEN s.Fecha_inicio AND s.Fecha_fin
         WHERE a.ID_estado = 3 AND a.Metodo_registro = 'Sistema'
           AND NOT EXISTS (SELECT 1 FROM Justificacion_inasistencia ji WHERE ji.ID_asistencia = a.ID_asistencia)
        UNION ALL
        SELECT '31 Claves foráneas huérfanas', (
               (SELECT COUNT(*) FROM Asistencia a
                 WHERE NOT EXISTS (SELECT 1 FROM Estudiante e WHERE e.ID_estudiante = a.ID_estudiante)
                    OR NOT EXISTS (SELECT 1 FROM Historial_estudiante h WHERE h.ID_historial = a.ID_historial))
             + (SELECT COUNT(*) FROM Historial_estudiante h
                 WHERE NOT EXISTS (SELECT 1 FROM Estudiante e WHERE e.ID_estudiante = h.ID_estudiante)
                    OR NOT EXISTS (SELECT 1 FROM Grado_seccion g WHERE g.ID_gradoseccion = h.ID_gradoseccion))
             + (SELECT COUNT(*) FROM Asignacion_docente a
                 WHERE NOT EXISTS (SELECT 1 FROM Docente_guia d WHERE d.ID_docente = a.ID_docente)
                    OR NOT EXISTS (SELECT 1 FROM Grado_seccion g WHERE g.ID_gradoseccion = a.ID_gradoseccion))
             + (SELECT COUNT(*) FROM Justificacion_inasistencia j
                 WHERE NOT EXISTS (SELECT 1 FROM Asistencia a WHERE a.ID_asistencia = j.ID_asistencia))
             + (SELECT COUNT(*) FROM Bitacora_actitudinal b
                 WHERE NOT EXISTS (SELECT 1 FROM Actitudinal_est a WHERE a.ID_actitudinal = b.ID_actitudinal)
                    OR NOT EXISTS (SELECT 1 FROM Solicitud_actitudinal s WHERE s.ID_solicitud = b.ID_solicitud))
             + (SELECT COUNT(*) FROM Actitudinal_est a
                 WHERE NOT EXISTS (SELECT 1 FROM Periodo_acad p WHERE p.ID_periodo = a.ID_periodo))
             + (SELECT COUNT(*) FROM Grado_seccion g
                 WHERE NOT EXISTS (SELECT 1 FROM Ciclo_escolar c WHERE c.Anio = g.Anio)))
    ) controles
    ORDER BY Control;
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 6.11 Suspensiones y permisos de estudiantes
--      Una suspensión cubre días de UN bimestre de la jornada del
--      estudiante y lleva un comentario obligatorio. Dos tipos:
--        Disciplinaria: empieza hoy o después; sus días lectivos se cierran
--          como Suspendido (prv_cerrar_asistencia_dia). No cambia días
--          pasados.
--        Justificada (permiso por motivo Médico, Familiar u Otro): puede
--          ser de fechas pasadas, de hoy o futuras; sus días lectivos se
--          cierran como Justificado y las ausencias ya registradas en el
--          rango pasan a Justificado. Presente y Tarde no cambian.
--      Los días Suspendido y Justificado no cuentan en las métricas.
-- ---------------------------------------------------------------------

DELIMITER $$

-- Registra una suspensión o un permiso justificado.
--   p_id_solicitud (opcional, solo Disciplinaria): la incidencia aprobada
--     que la originó.
--   p_tipo: 'Disciplinaria' (NULL = Disciplinaria) o 'Justificada'.
--   p_motivo: solo Justificada: 'Médico', 'Familiar' u 'Otro'.
-- Disciplinaria: si hoy ya se cerró y el estudiante quedó Ausente (sin
-- justificación), ese registro pasa a Suspendido.
-- Justificada: toda Ausente del rango pasa a Justificado; si alguna tiene
-- una justificación pendiente, se rechaza hasta resolverla.
-- EJEMPLO: CALL sp_registrar_suspension(15, '2026-03-09', '2026-03-11',
--               'Agresión a un compañero', NULL, 'Disciplinaria', NULL, 'direccion@colegio');
-- EJEMPLO: CALL sp_registrar_suspension(15, '2026-02-02', '2026-02-06',
--               'Operación de apéndice', NULL, 'Justificada', 'Médico', 'secretaria@colegio');
DROP PROCEDURE IF EXISTS sp_registrar_suspension$$
CREATE PROCEDURE sp_registrar_suspension(
    IN p_id_estudiante INT,
    IN p_fecha_inicio  DATE,
    IN p_fecha_fin     DATE,
    IN p_comentario    VARCHAR(500),
    IN p_id_solicitud  INT,
    IN p_tipo          VARCHAR(15),
    IN p_motivo        VARCHAR(20),
    IN p_usuario       VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_comentario VARCHAR(500);
    DECLARE v_tipo VARCHAR(15);
    DECLARE v_motivo VARCHAR(20);
    DECLARE v_estado_est INT DEFAULT NULL;
    DECLARE v_hist INT DEFAULT NULL;
    DECLARE v_fin_hist DATE;
    DECLARE v_anio INT;
    DECLARE v_jornada INT;
    DECLARE v_periodo INT DEFAULT NULL;
    DECLARE v_periodo_fin INT DEFAULT NULL;
    DECLARE v_inicio_bim DATE;
    DECLARE v_fin_bim DATE;
    DECLARE v_unidad INT;
    DECLARE v_choque VARCHAR(128) DEFAULT NULL;
    DECLARE v_pendiente DATE DEFAULT NULL;
    DECLARE v_sol_est INT DEFAULT NULL;
    DECLARE v_sol_estado INT;
    DECLARE v_id INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_comentario = NULLIF(TRIM(p_comentario), '');
    SET v_tipo = CASE UPPER(TRIM(COALESCE(p_tipo, 'Disciplinaria')))
                     WHEN 'DISCIPLINARIA' THEN 'Disciplinaria'
                     WHEN 'JUSTIFICADA' THEN 'Justificada'
                 END;
    SET v_motivo = CASE UPPER(TRIM(p_motivo))
                       WHEN 'MÉDICO' THEN 'Médico'
                       WHEN 'MEDICO' THEN 'Médico'
                       WHEN 'FAMILIAR' THEN 'Familiar'
                       WHEN 'OTRO' THEN 'Otro'
                   END;

    IF v_tipo IS NULL THEN
        CALL prv_error('Tipo de suspensión inválido. Use Disciplinaria o Justificada.');
    END IF;
    IF v_tipo = 'Justificada' AND v_motivo IS NULL THEN
        CALL prv_error('Un permiso justificado necesita su motivo: Médico, Familiar u Otro.');
    END IF;
    IF v_tipo = 'Justificada' AND p_id_solicitud IS NOT NULL THEN
        CALL prv_error('Un permiso justificado no sale de una incidencia actitudinal.');
    END IF;
    IF v_tipo = 'Disciplinaria' THEN
        SET v_motivo = NULL;
    END IF;
    IF p_fecha_inicio IS NULL OR p_fecha_fin IS NULL THEN
        CALL prv_error('Las fechas de inicio y fin de la suspensión son obligatorias.');
    END IF;
    IF p_fecha_fin < p_fecha_inicio THEN
        CALL prv_error('La fecha de fin no puede ser anterior a la de inicio.');
    END IF;
    IF v_tipo = 'Disciplinaria' AND p_fecha_inicio < fn_hoy() THEN
        CALL prv_error('La suspensión no puede empezar en una fecha pasada.');
    END IF;
    IF v_comentario IS NULL THEN
        CALL prv_error('El comentario de la suspensión es obligatorio.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_registrar_suspension';

    -- Bloquea al estudiante: dos registros a la vez no pueden traslaparse.
    SELECT Estado INTO v_estado_est FROM Estudiante
     WHERE ID_estudiante = p_id_estudiante FOR UPDATE;
    IF v_estado_est IS NULL THEN
        CALL prv_error('El estudiante indicado no existe.');
    END IF;
    IF v_estado_est <> 1 THEN
        CALL prv_error('El estudiante está inactivo.');
    END IF;

    SET v_hist = fn_historial_en_fecha(p_id_estudiante, p_fecha_inicio);
    IF v_hist IS NULL THEN
        CALL prv_error(CONCAT('El estudiante no tiene inscripción vigente el ', DATE_FORMAT(p_fecha_inicio, '%d/%m/%Y'), '.'));
    END IF;

    SELECT h.Fecha_fin, gs.Anio, gs.ID_jornada
      INTO v_fin_hist, v_anio, v_jornada
      FROM Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
     WHERE h.ID_historial = v_hist;
    IF p_fecha_fin > COALESCE(v_fin_hist, fn_fin_anio(v_anio)) THEN
        CALL prv_error('La suspensión termina después de la inscripción vigente del estudiante.');
    END IF;

    SET v_periodo = fn_periodo_de_fecha(v_jornada, p_fecha_inicio);
    IF v_periodo IS NULL THEN
        CALL prv_error('La fecha de inicio está fuera de los bimestres configurados de la jornada.');
    END IF;
    SET v_periodo_fin = fn_periodo_de_fecha(v_jornada, p_fecha_fin);
    IF NOT (v_periodo_fin <=> v_periodo) THEN
        SELECT pj.Fecha_inicio, pj.Fecha_fin, p.Unidad INTO v_inicio_bim, v_fin_bim, v_unidad
          FROM Periodo_jornada pj JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
         WHERE pj.ID_periodo = v_periodo AND pj.ID_jornada = v_jornada;
        CALL prv_error(CONCAT('La suspensión debe quedar dentro del bimestre ', v_unidad, ' (',
                              DATE_FORMAT(v_inicio_bim, '%d/%m/%Y'), ' al ', DATE_FORMAT(v_fin_bim, '%d/%m/%Y'), ').'));
    END IF;

    IF fn_dias_lectivos_rango(v_jornada, p_fecha_inicio, p_fecha_fin) = 0 THEN
        CALL prv_error('El rango no tiene días lectivos para la jornada del estudiante.');
    END IF;

    SELECT CONCAT('Ya tiene una suspensión del ', DATE_FORMAT(Fecha_inicio, '%d/%m/%Y'),
                  ' al ', DATE_FORMAT(Fecha_fin, '%d/%m/%Y'), ' que se cruza con estas fechas.')
      INTO v_choque
      FROM Suspension_estudiante
     WHERE ID_estudiante = p_id_estudiante AND Estado = 1
       AND Fecha_inicio <= p_fecha_fin AND Fecha_fin >= p_fecha_inicio
     ORDER BY Fecha_inicio
     LIMIT 1;
    IF v_choque IS NOT NULL THEN
        CALL prv_error(v_choque);
    END IF;

    IF p_id_solicitud IS NOT NULL THEN
        SELECT ID_estudiante, Estado_solicitud INTO v_sol_est, v_sol_estado
          FROM Solicitud_actitudinal WHERE ID_solicitud = p_id_solicitud;
        IF v_sol_est IS NULL THEN
            CALL prv_error('La incidencia indicada no existe.');
        END IF;
        IF v_sol_est <> p_id_estudiante THEN
            CALL prv_error('La incidencia indicada es de otro estudiante.');
        END IF;
        IF v_sol_estado <> 2 THEN
            CALL prv_error('Solo una incidencia aprobada puede originar una suspensión.');
        END IF;
    END IF;

    -- Un permiso justificado no pisa una justificación que espera resolución.
    IF v_tipo = 'Justificada' THEN
        SELECT MIN(a.Fecha) INTO v_pendiente
          FROM Asistencia a
          JOIN Justificacion_inasistencia ji ON ji.ID_asistencia = a.ID_asistencia AND ji.Estado_justificacion = 1
         WHERE a.ID_estudiante = p_id_estudiante
           AND a.Fecha BETWEEN p_fecha_inicio AND p_fecha_fin
           AND a.ID_estado = 3;
        IF v_pendiente IS NOT NULL THEN
            CALL prv_error(CONCAT('La ausencia del ', DATE_FORMAT(v_pendiente, '%d/%m/%Y'),
                                  ' tiene una justificación pendiente; resuélvala antes de registrar el permiso.'));
        END IF;
    END IF;

    INSERT INTO Suspension_estudiante
        (ID_estudiante, ID_historial, ID_periodo, ID_solicitud, Tipo, Motivo, Fecha_inicio, Fecha_fin,
         Fecha_fin_original, Comentario, Estado, Usuario_registro, Fecha_registro)
    VALUES
        (p_id_estudiante, v_hist, v_periodo, p_id_solicitud, v_tipo, v_motivo, p_fecha_inicio, p_fecha_fin,
         p_fecha_fin, v_comentario, 1, TRIM(p_usuario), fn_ahora());
    SET v_id = LAST_INSERT_ID();

    IF v_tipo = 'Disciplinaria' THEN
        -- Solo puede existir el registro de hoy (el inicio no es pasado): si el
        -- cierre ya lo dejó Ausente, pasa a Suspendido.
        UPDATE Asistencia a
           SET a.ID_estado = 4,
               a.Observacion = LEFT(CONCAT('Suspendido: ', v_comentario), 255)
         WHERE a.ID_estudiante = p_id_estudiante
           AND a.Fecha BETWEEN p_fecha_inicio AND p_fecha_fin
           AND a.ID_estado = 3
           AND a.Metodo_registro = 'Sistema'
           AND NOT EXISTS (SELECT 1 FROM Justificacion_inasistencia ji
                            WHERE ji.ID_asistencia = a.ID_asistencia);
    ELSE
        -- Toda Ausente del rango (del cierre o de una corrección) pasa a
        -- Justificado; Presente y Tarde se quedan como están.
        UPDATE Asistencia a
           SET a.ID_estado = 5,
               a.Hora = NULL,
               a.Metodo_registro = 'Sistema',
               a.Observacion = LEFT(CONCAT('Justificado: ', v_comentario), 255)
         WHERE a.ID_estudiante = p_id_estudiante
           AND a.Fecha BETWEEN p_fecha_inicio AND p_fecha_fin
           AND a.ID_estado = 3;
    END IF;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT s.ID_suspension, s.ID_estudiante, s.ID_periodo, s.Tipo, s.Motivo, s.Fecha_inicio, s.Fecha_fin,
           fn_dias_lectivos_rango(v_jornada, s.Fecha_inicio, s.Fecha_fin) AS Dias_lectivos,
           (SELECT COUNT(*) FROM Asistencia a
             WHERE a.ID_estudiante = s.ID_estudiante AND a.Fecha BETWEEN s.Fecha_inicio AND s.Fecha_fin
               AND a.ID_estado = 5) AS Dias_justificados
      FROM Suspension_estudiante s
     WHERE s.ID_suspension = v_id;
END$$

-- Levanta una suspensión o permiso vigente: el estudiante regresa en p_fecha_regreso
-- (hoy o después; NULL = hoy). Si la suspensión aún no empezaba, queda
-- anulada (Estado = 2); si ya empezó, Fecha_fin pasa al día anterior al
-- regreso. Los días ya cerrados como Suspendido no cambian.
-- EJEMPLO: CALL sp_levantar_suspension(3, '2026-03-11', 'Acuerdo con los padres', 'direccion@colegio');
DROP PROCEDURE IF EXISTS sp_levantar_suspension$$
CREATE PROCEDURE sp_levantar_suspension(
    IN p_id_suspension INT,
    IN p_fecha_regreso DATE,
    IN p_motivo        VARCHAR(255),
    IN p_usuario       VARCHAR(100)
)
BEGIN
    DECLARE v_tx TINYINT DEFAULT 0;
    DECLARE v_motivo VARCHAR(255);
    DECLARE v_regreso DATE;
    DECLARE v_estado INT DEFAULT NULL;
    DECLARE v_estudiante INT;
    DECLARE v_inicio DATE;
    DECLARE v_fin DATE;
    DECLARE v_ultimo DATE DEFAULT NULL;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_tx = 1 THEN ROLLBACK; END IF;
        SET @asistencia_qr_contexto = NULL;
        RESIGNAL;
    END;

    CALL prv_validar_sin_transaccion();

    SET v_motivo = NULLIF(TRIM(p_motivo), '');
    SET v_regreso = COALESCE(p_fecha_regreso, fn_hoy());

    IF v_motivo IS NULL THEN
        CALL prv_error('Debe indicar el motivo.');
    END IF;
    IF p_usuario IS NULL OR CHAR_LENGTH(TRIM(p_usuario)) = 0 THEN
        CALL prv_error('Debe indicar el usuario responsable.');
    END IF;
    IF v_regreso < fn_hoy() THEN
        CALL prv_error('La fecha de regreso no puede ser pasada.');
    END IF;

    START TRANSACTION;
    SET v_tx = 1;
    SET @asistencia_qr_contexto = 'sp_levantar_suspension';

    SELECT Estado, ID_estudiante, Fecha_inicio, Fecha_fin
      INTO v_estado, v_estudiante, v_inicio, v_fin
      FROM Suspension_estudiante
     WHERE ID_suspension = p_id_suspension
       FOR UPDATE;
    IF v_estado IS NULL THEN
        CALL prv_error('La suspensión indicada no existe.');
    END IF;
    IF v_estado <> 1 THEN
        CALL prv_error('La suspensión ya está anulada.');
    END IF;
    IF v_regreso > v_fin THEN
        CALL prv_error(CONCAT('La suspensión ya termina el ', DATE_FORMAT(v_fin, '%d/%m/%Y'), '.'));
    END IF;

    -- Un día que ya se cerró como Suspendido o Justificado se queda así.
    SELECT MAX(Fecha) INTO v_ultimo
      FROM Asistencia
     WHERE ID_estudiante = v_estudiante AND ID_estado IN (4, 5)
       AND Fecha BETWEEN v_regreso AND v_fin;
    IF v_ultimo IS NOT NULL THEN
        CALL prv_error(CONCAT('El ', DATE_FORMAT(v_ultimo, '%d/%m/%Y'), ' ya se cerró como ',
                              (SELECT IF(Tipo = 'Justificada', 'Justificado', 'Suspendido') FROM Suspension_estudiante WHERE ID_suspension = p_id_suspension),
                              '; el regreso puede ser desde el ',
                              DATE_FORMAT(DATE_ADD(v_ultimo, INTERVAL 1 DAY), '%d/%m/%Y'), '.'));
    END IF;

    IF v_regreso <= v_inicio THEN
        UPDATE Suspension_estudiante
           SET Estado = 2,
               Motivo_levantamiento = v_motivo,
               Usuario_levantamiento = TRIM(p_usuario),
               Fecha_levantamiento = fn_ahora()
         WHERE ID_suspension = p_id_suspension;
    ELSE
        UPDATE Suspension_estudiante
           SET Fecha_fin = DATE_SUB(v_regreso, INTERVAL 1 DAY),
               Motivo_levantamiento = v_motivo,
               Usuario_levantamiento = TRIM(p_usuario),
               Fecha_levantamiento = fn_ahora()
         WHERE ID_suspension = p_id_suspension;
    END IF;

    COMMIT;
    SET v_tx = 0;
    SET @asistencia_qr_contexto = NULL;

    SELECT ID_suspension, Estado, Fecha_inicio, Fecha_fin, Fecha_fin_original
      FROM Suspension_estudiante
     WHERE ID_suspension = p_id_suspension;
END$$

DELIMITER ;
