-- =====================================================================
-- 7. TRIGGERS, EVENTOS Y VISTAS (en diferentes docuementos)
-- =====================================================================
-- Clasificación de cada trigger:
--   [Validación]     normaliza y da mensajes claros en tablas de catálogo
--                    que Filament edita directamente.
--   [Integridad]     última barrera: reglas que CHECK/UNIQUE no expresan
--                    (traslapes, coherencia entre tablas, inmutabilidad).
--   [Protección]     rechaza escrituras directas en tablas protegidas.
--   [Sincronización] mantiene datos derivados (fotografías, filas de
--                    calendario, cierre de asignaciones al desactivar).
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
-- 7.1 Catálogos editables directamente
--     (excepto Dia_no_laborable_jornada, que solo se escribe con sus
--     procedimientos; sus triggers siguen aquí junto a los demás catálogos)
-- ---------------------------------------------------------------------

-- [Validación] Estudiante
DROP TRIGGER IF EXISTS trg_estudiante_bi$$
CREATE TRIGGER trg_estudiante_bi
BEFORE INSERT ON Estudiante
FOR EACH ROW
BEGIN
    SET NEW.Nombre = TRIM(NEW.Nombre);
    SET NEW.Apellido = TRIM(NEW.Apellido);
    SET NEW.Codigo_personal = TRIM(NEW.Codigo_personal);

    IF NEW.Nombre = '' THEN CALL prv_error('El nombre del estudiante no puede estar vacío.'); END IF;
    IF NEW.Apellido = '' THEN CALL prv_error('El apellido del estudiante no puede estar vacío.'); END IF;
    IF NEW.Codigo_personal = '' THEN CALL prv_error('El código personal no puede estar vacío.'); END IF;
END$$

-- [Validación + Integridad] Estudiante: no se desactiva con una inscripción
-- abierta (quedaría generando ausencias); debe usarse sp_retirar_estudiante.
DROP TRIGGER IF EXISTS trg_estudiante_bu$$
CREATE TRIGGER trg_estudiante_bu
BEFORE UPDATE ON Estudiante
FOR EACH ROW
BEGIN
    SET NEW.Nombre = TRIM(NEW.Nombre);
    SET NEW.Apellido = TRIM(NEW.Apellido);
    SET NEW.Codigo_personal = TRIM(NEW.Codigo_personal);

    IF NEW.Nombre = '' THEN CALL prv_error('El nombre del estudiante no puede estar vacío.'); END IF;
    IF NEW.Apellido = '' THEN CALL prv_error('El apellido del estudiante no puede estar vacío.'); END IF;
    IF NEW.Codigo_personal = '' THEN CALL prv_error('El código personal no puede estar vacío.'); END IF;

    IF OLD.Estado = 1 AND NEW.Estado = 2
       AND EXISTS (SELECT 1
                     FROM Historial_estudiante h
                     JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                    WHERE h.ID_estudiante = NEW.ID_estudiante
                      AND h.Fecha_fin IS NULL
                      AND gs.Anio >= YEAR(fn_hoy())) THEN
        CALL prv_error('El estudiante tiene una inscripción abierta. Use sp_retirar_estudiante para retirarlo.');
    END IF;
END$$

-- [Validación] Jornada
DROP TRIGGER IF EXISTS trg_jornada_bi$$
CREATE TRIGGER trg_jornada_bi
BEFORE INSERT ON Jornada
FOR EACH ROW
BEGIN
    SET NEW.Nombre_jornada = TRIM(NEW.Nombre_jornada);
    IF NEW.Nombre_jornada = '' THEN
        CALL prv_error('El nombre de la jornada no puede estar vacío.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_jornada_bu$$
CREATE TRIGGER trg_jornada_bu
BEFORE UPDATE ON Jornada
FOR EACH ROW
BEGIN
    SET NEW.Nombre_jornada = TRIM(NEW.Nombre_jornada);
    IF NEW.Nombre_jornada = '' THEN
        CALL prv_error('El nombre de la jornada no puede estar vacío.');
    END IF;
END$$

-- [Sincronización] Una jornada nueva recibe su fila de fechas (vacía) en
-- cada bimestre existente, para que siempre exista (bimestre, jornada).
DROP TRIGGER IF EXISTS trg_jornada_ai$$
CREATE TRIGGER trg_jornada_ai
AFTER INSERT ON Jornada
FOR EACH ROW
BEGIN
    DECLARE v_contexto_previo VARCHAR(64);
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        SET @asistencia_qr_contexto = v_contexto_previo;
        RESIGNAL;
    END;

    SET v_contexto_previo = @asistencia_qr_contexto;
    SET @asistencia_qr_contexto = 'trg_jornada_ai';

    INSERT INTO Periodo_jornada (ID_periodo, ID_jornada)
    SELECT ID_periodo, NEW.ID_jornada FROM Periodo_acad;

    SET @asistencia_qr_contexto = v_contexto_previo;
END$$

-- [Validación] Docente
DROP TRIGGER IF EXISTS trg_docente_bi$$
CREATE TRIGGER trg_docente_bi
BEFORE INSERT ON Docente_guia
FOR EACH ROW
BEGIN
    SET NEW.Codigo_docente = TRIM(NEW.Codigo_docente);
    SET NEW.Nombre = TRIM(NEW.Nombre);
    SET NEW.Apellido = TRIM(NEW.Apellido);
    SET NEW.Telefono = NULLIF(TRIM(NEW.Telefono), '');
    SET NEW.Correo = NULLIF(LOWER(TRIM(NEW.Correo)), '');

    IF NEW.Codigo_docente = '' THEN CALL prv_error('El código del docente es obligatorio.'); END IF;
    IF NEW.Nombre = '' THEN CALL prv_error('El nombre del docente es obligatorio.'); END IF;
    IF NEW.Apellido = '' THEN CALL prv_error('El apellido del docente es obligatorio.'); END IF;
END$$

DROP TRIGGER IF EXISTS trg_docente_bu$$
CREATE TRIGGER trg_docente_bu
BEFORE UPDATE ON Docente_guia
FOR EACH ROW
BEGIN
    SET NEW.Codigo_docente = TRIM(NEW.Codigo_docente);
    SET NEW.Nombre = TRIM(NEW.Nombre);
    SET NEW.Apellido = TRIM(NEW.Apellido);
    SET NEW.Telefono = NULLIF(TRIM(NEW.Telefono), '');
    SET NEW.Correo = NULLIF(LOWER(TRIM(NEW.Correo)), '');

    IF NEW.Codigo_docente = '' THEN CALL prv_error('El código del docente es obligatorio.'); END IF;
    IF NEW.Nombre = '' THEN CALL prv_error('El nombre del docente es obligatorio.'); END IF;
    IF NEW.Apellido = '' THEN CALL prv_error('El apellido del docente es obligatorio.'); END IF;

    -- Un docente sin usuario puede vincularse después; una vez vinculado, no
    -- se pasa a otro usuario ni se desvincula. La FK hacia users (migración
    -- de Laravel) es RESTRICT: un usuario que fue docente no se elimina.
    IF OLD.ID_usuario IS NOT NULL AND NOT (NEW.ID_usuario <=> OLD.ID_usuario) THEN
        CALL prv_error('El usuario vinculado a un docente no se puede cambiar.');
    END IF;
END$$

-- [Sincronización] Al desactivar un docente (antes trg_docente_desactivar):
--   * asignaciones que ya iniciaron y siguen vigentes terminan AYER;
--   * asignaciones que inician hoy o después se CANCELAN (ya no se borran).
-- Así un docente inactivo nunca queda con asignaciones activas ni programadas.
DROP TRIGGER IF EXISTS trg_docente_au$$
CREATE TRIGGER trg_docente_au
AFTER UPDATE ON Docente_guia
FOR EACH ROW
BEGIN
    DECLARE v_contexto_previo VARCHAR(64);
    DECLARE v_hoy DATE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        SET @asistencia_qr_contexto = v_contexto_previo;
        RESIGNAL;
    END;

    IF OLD.Estado = 1 AND NEW.Estado = 2 THEN
        SET v_contexto_previo = @asistencia_qr_contexto;
        SET @asistencia_qr_contexto = 'trg_docente_au';
        SET v_hoy = fn_hoy();

        UPDATE Asignacion_docente a
          JOIN Grado_seccion gs ON gs.ID_gradoseccion = a.ID_gradoseccion
           SET a.Fecha_fin = DATE_SUB(v_hoy, INTERVAL 1 DAY),
               a.Motivo_cambio = 'Docente desactivado'
         WHERE a.ID_docente = NEW.ID_docente
           AND a.Estado <> 4
           AND a.Fecha_inicio < v_hoy
           AND COALESCE(a.Fecha_fin, fn_fin_anio(gs.Anio)) >= v_hoy;

        UPDATE Asignacion_docente
           SET Estado = 4,
               Motivo_cambio = 'Docente desactivado'
         WHERE ID_docente = NEW.ID_docente
           AND Estado <> 4
           AND Fecha_inicio >= v_hoy;

        SET @asistencia_qr_contexto = v_contexto_previo;
    END IF;
END$$

-- [Validación + Integridad] Nivel académico: el código no puede cambiar si
-- ya hay secciones que lo usan (cambiaría las reglas de grados/carrera).
DROP TRIGGER IF EXISTS trg_nivel_bi$$
CREATE TRIGGER trg_nivel_bi
BEFORE INSERT ON Nivel_academico
FOR EACH ROW
BEGIN
    SET NEW.Codigo_nivel = UPPER(TRIM(NEW.Codigo_nivel));
    SET NEW.Nombre_nivel = TRIM(NEW.Nombre_nivel);
    IF NEW.Codigo_nivel NOT IN ('PRE', 'PRI', 'BAS', 'DIV') THEN
        CALL prv_error('Código de nivel inválido. Use PRE, PRI, BAS o DIV.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_nivel_bu$$
CREATE TRIGGER trg_nivel_bu
BEFORE UPDATE ON Nivel_academico
FOR EACH ROW
BEGIN
    SET NEW.Codigo_nivel = UPPER(TRIM(NEW.Codigo_nivel));
    SET NEW.Nombre_nivel = TRIM(NEW.Nombre_nivel);
    IF NEW.Codigo_nivel NOT IN ('PRE', 'PRI', 'BAS', 'DIV') THEN
        CALL prv_error('Código de nivel inválido. Use PRE, PRI, BAS o DIV.');
    END IF;
    IF NEW.Codigo_nivel <> OLD.Codigo_nivel
       AND EXISTS (SELECT 1 FROM Grado_seccion WHERE ID_nivel = OLD.ID_nivel) THEN
        CALL prv_error('No se puede cambiar el código de un nivel que ya tiene secciones.');
    END IF;
END$$

-- [Validación] Carrera
DROP TRIGGER IF EXISTS trg_carrera_bi$$
CREATE TRIGGER trg_carrera_bi
BEFORE INSERT ON Carrera
FOR EACH ROW
BEGIN
    SET NEW.Nombre_carrera = TRIM(NEW.Nombre_carrera);
    IF NEW.Nombre_carrera = '' THEN
        CALL prv_error('El nombre de la carrera no puede estar vacío.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_carrera_bu$$
CREATE TRIGGER trg_carrera_bu
BEFORE UPDATE ON Carrera
FOR EACH ROW
BEGIN
    SET NEW.Nombre_carrera = TRIM(NEW.Nombre_carrera);
    IF NEW.Nombre_carrera = '' THEN
        CALL prv_error('El nombre de la carrera no puede estar vacío.');
    END IF;
END$$

-- Reglas nivel/grado/carrera compartidas por los triggers de Grado_seccion:
--   PRE grados 1-3, PRI 1-6, BAS 1-3 sin carrera; DIV 1-3 (4to a 6to) con
--   carrera obligatoria y activa.
DROP PROCEDURE IF EXISTS prv_validar_grado_seccion$$
CREATE PROCEDURE prv_validar_grado_seccion(
    IN p_id_nivel      INT,
    IN p_grado         INT,
    IN p_id_carrera    INT,
    IN p_validar_activa TINYINT
)
BEGIN
    DECLARE v_codigo VARCHAR(10) DEFAULT NULL;
    DECLARE v_estado_carrera INT DEFAULT NULL;

    SELECT Codigo_nivel INTO v_codigo FROM Nivel_academico WHERE ID_nivel = p_id_nivel;

    IF v_codigo IS NULL THEN
        CALL prv_error('El nivel académico indicado no existe.');
    ELSEIF v_codigo = 'PRE' AND p_grado NOT BETWEEN 1 AND 3 THEN
        CALL prv_error('En Preprimaria solo se permiten grados del 1 al 3.');
    ELSEIF v_codigo = 'PRI' AND p_grado NOT BETWEEN 1 AND 6 THEN
        CALL prv_error('En Primaria solo se permiten grados del 1 al 6.');
    ELSEIF v_codigo = 'BAS' AND p_grado NOT BETWEEN 1 AND 3 THEN
        CALL prv_error('En Básico solo se permiten grados del 1 al 3.');
    ELSEIF v_codigo = 'DIV' AND p_grado NOT BETWEEN 1 AND 3 THEN
        CALL prv_error('En Diversificado solo se permiten grados del 1 al 3 (4to a 6to).');
    END IF;

    IF v_codigo <> 'DIV' AND p_id_carrera IS NOT NULL THEN
        CALL prv_error('Solo Diversificado puede tener carrera asignada.');
    END IF;

    IF v_codigo = 'DIV' THEN
        IF p_id_carrera IS NULL THEN
            CALL prv_error('Diversificado requiere una carrera asignada.');
        END IF;
        SELECT Estado INTO v_estado_carrera FROM Carrera WHERE ID_carrera = p_id_carrera;
        IF v_estado_carrera IS NULL THEN
            CALL prv_error('La carrera indicada no existe.');
        END IF;
        IF p_validar_activa = 1 AND v_estado_carrera <> 1 THEN
            CALL prv_error('La carrera indicada está inactiva.');
        END IF;
    END IF;
END$$

-- [Validación + Integridad] Grado_seccion
DROP TRIGGER IF EXISTS trg_gradoseccion_bi$$
CREATE TRIGGER trg_gradoseccion_bi
BEFORE INSERT ON Grado_seccion
FOR EACH ROW
BEGIN
    SET NEW.Seccion = UPPER(TRIM(NEW.Seccion));
    IF NEW.Seccion = '' THEN
        CALL prv_error('La sección no puede estar vacía.');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM Ciclo_escolar WHERE Anio = NEW.Anio) THEN
        CALL prv_error(CONCAT('El año ', NEW.Anio, ' no existe. Créelo con sp_crear_anio_academico.'));
    END IF;
    CALL prv_validar_grado_seccion(NEW.ID_nivel, NEW.Grado, NEW.ID_carrera, 1);
END$$

-- Una sección con estudiantes o docentes no puede cambiar de año, nivel,
-- grado, sección, jornada ni carrera: falsearía el historial y la asistencia.
DROP TRIGGER IF EXISTS trg_gradoseccion_bu$$
CREATE TRIGGER trg_gradoseccion_bu
BEFORE UPDATE ON Grado_seccion
FOR EACH ROW
BEGIN
    SET NEW.Seccion = UPPER(TRIM(NEW.Seccion));
    IF NEW.Seccion = '' THEN
        CALL prv_error('La sección no puede estar vacía.');
    END IF;

    IF (NEW.Anio <> OLD.Anio OR NEW.ID_nivel <> OLD.ID_nivel OR NEW.Grado <> OLD.Grado
        OR NEW.Seccion <> OLD.Seccion OR NEW.ID_jornada <> OLD.ID_jornada
        OR NOT (NEW.ID_carrera <=> OLD.ID_carrera)) THEN

        IF EXISTS (SELECT 1 FROM Historial_estudiante WHERE ID_gradoseccion = OLD.ID_gradoseccion)
           OR EXISTS (SELECT 1 FROM Asignacion_docente WHERE ID_gradoseccion = OLD.ID_gradoseccion) THEN
            CALL prv_error('La sección ya tiene estudiantes o docentes; no se puede modificar su estructura.');
        END IF;

        CALL prv_validar_grado_seccion(NEW.ID_nivel, NEW.Grado, NEW.ID_carrera,
                                       IF(NEW.ID_carrera <=> OLD.ID_carrera, 0, 1));
    END IF;
END$$

-- [Protección + Validación] Feriados y suspensiones. Ya no se editan
-- directamente: se registran con sp_registrar_dia_no_laborable y se anulan
-- con sp_anular_dia_no_laborable (que además cierra el día si ya pasó).
DROP TRIGGER IF EXISTS trg_dia_no_laborable_bi$$
CREATE TRIGGER trg_dia_no_laborable_bi
BEFORE INSERT ON Dia_no_laborable_jornada
FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Dia_no_laborable_jornada');
    SET NEW.Tipo = UPPER(TRIM(NEW.Tipo));
    SET NEW.Motivo = TRIM(NEW.Motivo);
    IF NEW.Tipo NOT IN ('FERIADO', 'SUSPENSION') THEN
        CALL prv_error('Tipo inválido. Use FERIADO o SUSPENSION.');
    END IF;
    IF NEW.Motivo = '' THEN
        CALL prv_error('El motivo es obligatorio.');
    END IF;
    -- Nace vigente y sin rastro de anulación.
    IF NEW.Estado <> 1 OR NEW.Motivo_anulacion IS NOT NULL OR NEW.Usuario_anulacion IS NOT NULL
       OR NEW.Fecha_anulacion IS NOT NULL THEN
        CALL prv_error('Un feriado o suspensión se registra vigente; para anularlo use sp_anular_dia_no_laborable.');
    END IF;
END$$

-- El rastro de anulación solo se escribe al pasar de vigente (1) a anulado
-- (2), y entonces es obligatorio. Al reactivar se conserva el de la última
-- anulación.
DROP TRIGGER IF EXISTS trg_dia_no_laborable_bu$$
CREATE TRIGGER trg_dia_no_laborable_bu
BEFORE UPDATE ON Dia_no_laborable_jornada
FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Dia_no_laborable_jornada');
    SET NEW.Tipo = UPPER(TRIM(NEW.Tipo));
    SET NEW.Motivo = TRIM(NEW.Motivo);
    IF NEW.Tipo NOT IN ('FERIADO', 'SUSPENSION') THEN
        CALL prv_error('Tipo inválido. Use FERIADO o SUSPENSION.');
    END IF;
    IF NEW.Motivo = '' THEN
        CALL prv_error('El motivo es obligatorio.');
    END IF;
    IF NEW.ID_jornada <> OLD.ID_jornada OR NEW.Fecha <> OLD.Fecha THEN
        CALL prv_error('No se puede cambiar la jornada o la fecha de un feriado o suspensión.');
    END IF;

    SET NEW.Motivo_anulacion = NULLIF(TRIM(NEW.Motivo_anulacion), '');
    SET NEW.Usuario_anulacion = NULLIF(TRIM(NEW.Usuario_anulacion), '');
    IF OLD.Estado = 1 AND NEW.Estado = 2 THEN
        IF NEW.Motivo_anulacion IS NULL OR NEW.Usuario_anulacion IS NULL OR NEW.Fecha_anulacion IS NULL THEN
            CALL prv_error('Para anular indique el motivo, el usuario y la fecha de anulación.');
        END IF;
    ELSEIF NOT (NEW.Motivo_anulacion <=> OLD.Motivo_anulacion)
           OR NOT (NEW.Usuario_anulacion <=> OLD.Usuario_anulacion)
           OR NOT (NEW.Fecha_anulacion <=> OLD.Fecha_anulacion) THEN
        CALL prv_error('El rastro de anulación solo se registra al anular y no se modifica.');
    END IF;
END$$

-- Se anulan (Estado = 2), no se borran: el registro explica por qué ese día
-- no tuvo asistencia.
DROP TRIGGER IF EXISTS trg_dia_no_laborable_bd$$
CREATE TRIGGER trg_dia_no_laborable_bd
BEFORE DELETE ON Dia_no_laborable_jornada
FOR EACH ROW
BEGIN
    CALL prv_error('Los feriados y suspensiones no se eliminan; use sp_anular_dia_no_laborable.');
END$$

-- [Validación + Integridad] Categorías: una categoría con solicitudes no
-- puede cambiar de severidad (cambiaría si suma o resta).
DROP TRIGGER IF EXISTS trg_categoria_bi$$
CREATE TRIGGER trg_categoria_bi
BEFORE INSERT ON Categoria_incidencia_actitudinal
FOR EACH ROW
BEGIN
    SET NEW.Nombre_categoria = TRIM(NEW.Nombre_categoria);
    SET NEW.Nivel_severidad = UPPER(TRIM(NEW.Nivel_severidad));
    IF NEW.Nombre_categoria = '' THEN
        CALL prv_error('El nombre de la categoría no puede estar vacío.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_categoria_bu$$
CREATE TRIGGER trg_categoria_bu
BEFORE UPDATE ON Categoria_incidencia_actitudinal
FOR EACH ROW
BEGIN
    SET NEW.Nombre_categoria = TRIM(NEW.Nombre_categoria);
    SET NEW.Nivel_severidad = UPPER(TRIM(NEW.Nivel_severidad));
    IF NEW.Nombre_categoria = '' THEN
        CALL prv_error('El nombre de la categoría no puede estar vacío.');
    END IF;
    IF NEW.Nivel_severidad <> OLD.Nivel_severidad
       AND EXISTS (SELECT 1 FROM Solicitud_actitudinal WHERE ID_categoria = OLD.ID_categoria) THEN
        CALL prv_error('No se puede cambiar la severidad de una categoría que ya tiene solicitudes.');
    END IF;
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 7.2 Tablas protegidas: calendario, asignaciones e historial
--     Cada BEFORE INSERT/UPDATE exige @asistencia_qr_contexto (solo la
--     activan los procedimientos) y además valida las reglas de la fila
--     como última barrera. Los BEFORE DELETE bloquean el borrado.
-- ---------------------------------------------------------------------

DELIMITER $$

-- [Protección] Ciclo_escolar ------------------------------------------
DROP TRIGGER IF EXISTS trg_ciclo_bi$$
CREATE TRIGGER trg_ciclo_bi BEFORE INSERT ON Ciclo_escolar FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Ciclo_escolar');
END$$

DROP TRIGGER IF EXISTS trg_ciclo_bu$$
CREATE TRIGGER trg_ciclo_bu BEFORE UPDATE ON Ciclo_escolar FOR EACH ROW
BEGIN
    CALL prv_error('Un año académico no se puede modificar.');
END$$

DROP TRIGGER IF EXISTS trg_ciclo_bd$$
CREATE TRIGGER trg_ciclo_bd BEFORE DELETE ON Ciclo_escolar FOR EACH ROW
BEGIN
    CALL prv_error('Un año académico no se puede eliminar.');
END$$

-- [Protección] Periodo_acad --------------------------------------------
-- Solo sp_crear_anio_academico inserta bimestres; nunca cambian ni se borran.
DROP TRIGGER IF EXISTS trg_periodo_acad_bi$$
CREATE TRIGGER trg_periodo_acad_bi BEFORE INSERT ON Periodo_acad FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Periodo_acad');
END$$

DROP TRIGGER IF EXISTS trg_periodo_acad_bu$$
CREATE TRIGGER trg_periodo_acad_bu BEFORE UPDATE ON Periodo_acad FOR EACH ROW
BEGIN
    CALL prv_error('No se puede modificar el bimestre o año de un período académico.');
END$$

DROP TRIGGER IF EXISTS trg_periodo_acad_bd$$
CREATE TRIGGER trg_periodo_acad_bd BEFORE DELETE ON Periodo_acad FOR EACH ROW
BEGIN
    CALL prv_error('No se pueden eliminar períodos académicos.');
END$$

-- [Integridad] Reglas de una fila de Periodo_jornada frente a sus vecinas:
-- dentro del año, B(n) inicia el día siguiente al fin de B(n-1) y, si
-- B(n+1) está configurado, B(n) termina el día anterior a su inicio.
DROP PROCEDURE IF EXISTS prv_validar_periodo_jornada$$
CREATE PROCEDURE prv_validar_periodo_jornada(
    IN p_id_periodo_jornada INT,
    IN p_id_periodo         INT,
    IN p_id_jornada         INT,
    IN p_inicio             DATE,
    IN p_fin                DATE
)
BEGIN
    DECLARE v_unidad INT;
    DECLARE v_anio INT;
    DECLARE v_prev_inicio DATE;
    DECLARE v_prev_fin DATE;
    DECLARE v_next_inicio DATE;

    SELECT Unidad, Anio INTO v_unidad, v_anio FROM Periodo_acad WHERE ID_periodo = p_id_periodo;

    IF p_inicio IS NOT NULL AND (YEAR(p_inicio) <> v_anio OR YEAR(p_fin) <> v_anio) THEN
        CALL prv_error(CONCAT('Las fechas del bimestre deben pertenecer al año ', v_anio, '.'));
    END IF;

    SELECT MAX(pj.Fecha_inicio), MAX(pj.Fecha_fin) INTO v_prev_inicio, v_prev_fin
      FROM Periodo_jornada pj JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
     WHERE p.Anio = v_anio AND p.Unidad = v_unidad - 1
       AND pj.ID_jornada = p_id_jornada AND pj.ID_periodo_jornada <> p_id_periodo_jornada;

    SELECT MAX(pj.Fecha_inicio) INTO v_next_inicio
      FROM Periodo_jornada pj JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
     WHERE p.Anio = v_anio AND p.Unidad = v_unidad + 1
       AND pj.ID_jornada = p_id_jornada AND pj.ID_periodo_jornada <> p_id_periodo_jornada;

    IF v_unidad > 1 AND p_inicio IS NOT NULL THEN
        IF v_prev_fin IS NULL THEN
            CALL prv_error('Debe configurar primero el bimestre anterior.');
        END IF;
        IF p_inicio <> DATE_ADD(v_prev_fin, INTERVAL 1 DAY) THEN
            CALL prv_error('El bimestre debe iniciar exactamente el día siguiente al fin del bimestre anterior.');
        END IF;
    END IF;

    IF v_unidad < 4 AND v_next_inicio IS NOT NULL THEN
        IF p_fin IS NULL THEN
            CALL prv_error('No puede quitar las fechas de un bimestre mientras el siguiente está configurado.');
        END IF;
        IF v_next_inicio <> DATE_ADD(p_fin, INTERVAL 1 DAY) THEN
            CALL prv_error('El fin del bimestre debe ser el día anterior al inicio del bimestre siguiente.');
        END IF;
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_periodo_jornada_bi$$
CREATE TRIGGER trg_periodo_jornada_bi BEFORE INSERT ON Periodo_jornada FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Periodo_jornada');
    IF NEW.Fecha_inicio IS NOT NULL OR NEW.Fecha_fin IS NOT NULL THEN
        CALL prv_error('Las fechas de los bimestres se configuran con sp_configurar_bimestres_jornada.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_periodo_jornada_bu$$
CREATE TRIGGER trg_periodo_jornada_bu BEFORE UPDATE ON Periodo_jornada FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Periodo_jornada');
    IF NEW.ID_periodo <> OLD.ID_periodo OR NEW.ID_jornada <> OLD.ID_jornada THEN
        CALL prv_error('No se puede cambiar el bimestre o la jornada de un período configurado.');
    END IF;
    CALL prv_validar_periodo_jornada(OLD.ID_periodo_jornada, NEW.ID_periodo, NEW.ID_jornada,
                                     NEW.Fecha_inicio, NEW.Fecha_fin);
END$$

DROP TRIGGER IF EXISTS trg_periodo_jornada_bd$$
CREATE TRIGGER trg_periodo_jornada_bd BEFORE DELETE ON Periodo_jornada FOR EACH ROW
BEGIN
    CALL prv_error('No se pueden eliminar períodos por jornada.');
END$$

-- [Protección + Integridad] Asignacion_docente ---------------------------
-- Valida fechas dentro del año de la sección y que no se traslape con otra
-- asignación no cancelada de la misma sección (rangos inclusivos).
DROP PROCEDURE IF EXISTS prv_validar_fechas_asignacion$$
CREATE PROCEDURE prv_validar_fechas_asignacion(
    IN p_id_asignacion   INT,
    IN p_id_gradoseccion INT,
    IN p_fecha_inicio    DATE,
    IN p_fecha_fin       DATE
)
BEGIN
    DECLARE v_anio INT DEFAULT NULL;
    DECLARE v_choque INT DEFAULT NULL;

    SELECT Anio INTO v_anio FROM Grado_seccion WHERE ID_gradoseccion = p_id_gradoseccion;
    IF v_anio IS NULL THEN
        CALL prv_error('La sección indicada no existe.');
    END IF;

    IF YEAR(p_fecha_inicio) <> v_anio OR (p_fecha_fin IS NOT NULL AND YEAR(p_fecha_fin) <> v_anio) THEN
        CALL prv_error(CONCAT('Las fechas de la asignación deben pertenecer al año de la sección (', v_anio, ').'));
    END IF;

    SELECT a.ID_asignacion INTO v_choque
      FROM Asignacion_docente a
     WHERE a.ID_gradoseccion = p_id_gradoseccion
       AND a.Estado <> 4
       AND a.ID_asignacion <> COALESCE(p_id_asignacion, 0)
       AND a.Fecha_inicio <= COALESCE(p_fecha_fin, fn_fin_anio(v_anio))
       AND COALESCE(a.Fecha_fin, fn_fin_anio(v_anio)) >= p_fecha_inicio
     LIMIT 1;

    IF v_choque IS NOT NULL THEN
        CALL prv_error(CONCAT('El período se traslapa con otra asignación docente de la sección (ID ', v_choque, ').'));
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_asignacion_bi$$
CREATE TRIGGER trg_asignacion_bi BEFORE INSERT ON Asignacion_docente FOR EACH ROW
BEGIN
    DECLARE v_estado_docente INT DEFAULT NULL;
    DECLARE v_anio INT;

    CALL prv_exigir_contexto('Asignacion_docente');

    SELECT Estado INTO v_estado_docente FROM Docente_guia WHERE ID_docente = NEW.ID_docente;
    IF v_estado_docente IS NULL THEN
        CALL prv_error('El docente indicado no existe.');
    END IF;
    IF v_estado_docente <> 1 THEN
        CALL prv_error('Un docente inactivo no puede recibir asignaciones.');
    END IF;

    CALL prv_validar_fechas_asignacion(NULL, NEW.ID_gradoseccion, NEW.Fecha_inicio, NEW.Fecha_fin);

    SELECT Anio INTO v_anio FROM Grado_seccion WHERE ID_gradoseccion = NEW.ID_gradoseccion;
    SET NEW.Motivo_cambio = NULLIF(TRIM(NEW.Motivo_cambio), '');
    SET NEW.Estado = fn_estado_asignacion(NEW.Fecha_inicio, NEW.Fecha_fin, v_anio, 0, fn_hoy());
END$$

-- Reglas de modificación:
--   * Sección, docente y fecha de inicio no cambian.
--   * Cancelada: inmutable.
--   * Finalizada (por fechas): no puede reactivarse ni cancelarse; su fin
--     solo puede adelantarse (corrección retroactiva) o formalizarse
--     (NULL → 31/12), nunca extenderse.
--   * Cancelar solo procede si está Activa o Programada.
--   * En cualquier otro caso el estado se recalcula desde las fechas.
DROP TRIGGER IF EXISTS trg_asignacion_bu$$
CREATE TRIGGER trg_asignacion_bu BEFORE UPDATE ON Asignacion_docente FOR EACH ROW
BEGIN
    DECLARE v_anio INT;
    DECLARE v_hoy DATE;
    DECLARE v_estado_previo INT;

    CALL prv_exigir_contexto('Asignacion_docente');

    IF NEW.ID_gradoseccion <> OLD.ID_gradoseccion OR NEW.ID_docente <> OLD.ID_docente
       OR NEW.Fecha_inicio <> OLD.Fecha_inicio THEN
        CALL prv_error('La sección, el docente y la fecha de inicio de una asignación no se pueden cambiar.');
    END IF;

    IF OLD.Estado = 4 THEN
        CALL prv_error('Una asignación cancelada no se puede modificar.');
    END IF;

    SELECT Anio INTO v_anio FROM Grado_seccion WHERE ID_gradoseccion = NEW.ID_gradoseccion;
    SET v_hoy = fn_hoy();
    SET v_estado_previo = fn_estado_asignacion(OLD.Fecha_inicio, OLD.Fecha_fin, v_anio, OLD.Estado, v_hoy);
    SET NEW.Motivo_cambio = NULLIF(TRIM(NEW.Motivo_cambio), '');

    IF v_estado_previo = 2
       AND (NEW.Estado = 4
            OR COALESCE(NEW.Fecha_fin, fn_fin_anio(v_anio)) > COALESCE(OLD.Fecha_fin, fn_fin_anio(v_anio))) THEN
        CALL prv_error('Una asignación finalizada no se puede reactivar, extender ni cancelar.');
    END IF;

    IF NEW.Estado = 4 THEN
        IF NEW.Motivo_cambio IS NULL THEN
            CALL prv_error('La cancelación requiere un motivo.');
        END IF;
    ELSE
        IF NOT (NEW.Fecha_fin <=> OLD.Fecha_fin) THEN
            CALL prv_validar_fechas_asignacion(OLD.ID_asignacion, NEW.ID_gradoseccion,
                                               NEW.Fecha_inicio, NEW.Fecha_fin);
        END IF;
        SET NEW.Estado = fn_estado_asignacion(NEW.Fecha_inicio, NEW.Fecha_fin, v_anio, 0, v_hoy);
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_asignacion_bd$$
CREATE TRIGGER trg_asignacion_bd BEFORE DELETE ON Asignacion_docente FOR EACH ROW
BEGIN
    CALL prv_error('Las asignaciones no se eliminan; use sp_cancelar_asignacion_docente.');
END$$

-- [Protección + Integridad + Sincronización] Historial_estudiante --------
-- Al insertar: valida año y traslapes y toma las FOTOGRAFÍAS del momento.
-- Al actualizar: solo se permite CERRAR una inscripción abierta; todo lo
-- demás (incluidas las fotografías) es inmutable.
DROP TRIGGER IF EXISTS trg_historial_bi$$
CREATE TRIGGER trg_historial_bi BEFORE INSERT ON Historial_estudiante FOR EACH ROW
BEGIN
    DECLARE v_nombre VARCHAR(50);
    DECLARE v_apellido VARCHAR(50);
    DECLARE v_codigo VARCHAR(20) DEFAULT NULL;
    DECLARE v_anio INT DEFAULT NULL;
    DECLARE v_jornada VARCHAR(50);

    CALL prv_exigir_contexto('Historial_estudiante');

    SELECT Nombre, Apellido, Codigo_personal INTO v_nombre, v_apellido, v_codigo
      FROM Estudiante WHERE ID_estudiante = NEW.ID_estudiante;
    IF v_codigo IS NULL THEN
        CALL prv_error('El estudiante indicado no existe.');
    END IF;

    SELECT gs.Anio, j.Nombre_jornada INTO v_anio, v_jornada
      FROM Grado_seccion gs JOIN Jornada j ON j.ID_jornada = gs.ID_jornada
     WHERE gs.ID_gradoseccion = NEW.ID_gradoseccion;
    IF v_anio IS NULL THEN
        CALL prv_error('La sección indicada no existe.');
    END IF;

    IF YEAR(NEW.Fecha_inicio) <> v_anio OR (NEW.Fecha_fin IS NOT NULL AND YEAR(NEW.Fecha_fin) <> v_anio) THEN
        CALL prv_error(CONCAT('Las fechas de la inscripción deben pertenecer al año de la sección (', v_anio, ').'));
    END IF;

    IF EXISTS (SELECT 1
                 FROM Historial_estudiante h
                 JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                WHERE h.ID_estudiante = NEW.ID_estudiante
                  AND h.Fecha_inicio <= COALESCE(NEW.Fecha_fin, fn_fin_anio(v_anio))
                  AND COALESCE(h.Fecha_fin, fn_fin_anio(gs.Anio)) >= NEW.Fecha_inicio) THEN
        CALL prv_error('Las fechas se traslapan con otra inscripción del estudiante.');
    END IF;

    SET NEW.Nombre_completo     = CONCAT(TRIM(v_nombre), ' ', TRIM(v_apellido));
    SET NEW.Codigo_personal     = v_codigo;
    SET NEW.Grado_seccion_texto = fn_texto_grado_seccion(NEW.ID_gradoseccion);
    SET NEW.Nombre_jornada      = v_jornada;
    SET NEW.Observacion_ingreso = NULLIF(TRIM(NEW.Observacion_ingreso), '');
END$$

DROP TRIGGER IF EXISTS trg_historial_bu$$
CREATE TRIGGER trg_historial_bu BEFORE UPDATE ON Historial_estudiante FOR EACH ROW
BEGIN
    DECLARE v_anio INT;

    CALL prv_exigir_contexto('Historial_estudiante');

    IF NEW.ID_estudiante <> OLD.ID_estudiante OR NEW.ID_gradoseccion <> OLD.ID_gradoseccion
       OR NEW.Fecha_inicio <> OLD.Fecha_inicio OR NEW.Tipo_ingreso <> OLD.Tipo_ingreso
       OR NOT (NEW.Observacion_ingreso <=> OLD.Observacion_ingreso)
       OR NEW.Usuario_registro <> OLD.Usuario_registro
       OR NEW.Nombre_completo <> OLD.Nombre_completo OR NEW.Codigo_personal <> OLD.Codigo_personal
       OR NEW.Grado_seccion_texto <> OLD.Grado_seccion_texto OR NEW.Nombre_jornada <> OLD.Nombre_jornada THEN
        CALL prv_error('Los datos de ingreso y las fotografías del historial no se pueden modificar.');
    END IF;

    IF OLD.Fecha_fin IS NOT NULL THEN
        CALL prv_error('Una inscripción cerrada no se puede modificar.');
    END IF;

    IF NEW.Fecha_fin IS NOT NULL THEN
        SELECT Anio INTO v_anio FROM Grado_seccion WHERE ID_gradoseccion = NEW.ID_gradoseccion;
        IF YEAR(NEW.Fecha_fin) <> v_anio THEN
            CALL prv_error('La fecha de cierre debe pertenecer al año de la sección.');
        END IF;
        IF EXISTS (SELECT 1 FROM Asistencia
                    WHERE ID_historial = OLD.ID_historial AND Fecha > NEW.Fecha_fin) THEN
            CALL prv_error('Hay asistencias de esta inscripción posteriores a la fecha de cierre.');
        END IF;
        IF EXISTS (SELECT 1 FROM Solicitud_actitudinal
                    WHERE ID_historial = OLD.ID_historial AND Fecha_incidencia > NEW.Fecha_fin) THEN
            CALL prv_error('Hay incidencias de esta inscripción posteriores a la fecha de cierre.');
        END IF;
    END IF;

    SET NEW.Motivo_salida = NULLIF(TRIM(NEW.Motivo_salida), '');
END$$

DROP TRIGGER IF EXISTS trg_historial_bd$$
CREATE TRIGGER trg_historial_bd BEFORE DELETE ON Historial_estudiante FOR EACH ROW
BEGIN
    CALL prv_error('El historial del estudiante no se puede eliminar.');
END$$

DELIMITER ;


-- ---------------------------------------------------------------------
-- 7.3 Tablas protegidas: asistencia, justificaciones y actitudinal
-- ---------------------------------------------------------------------

DELIMITER $$

-- [Integridad] Reglas de una fila de asistencia:
--   * la inscripción (historial) es del mismo estudiante, cubre la fecha y
--     su sección es del mismo año;
--   * al insertar: día lectivo de la jornada y estudiante activo;
--   * nada en el futuro;
--   * Presente/Tarde deben corresponder a la hora según el horario, salvo
--     un Presente con justificación aprobada (conserva la hora real de
--     llegada o la de inicio de la jornada si era ausencia).
-- p_id_asistencia es NULL al insertar.
DROP PROCEDURE IF EXISTS prv_validar_asistencia$$
CREATE PROCEDURE prv_validar_asistencia(
    IN p_id_asistencia INT,
    IN p_id_estudiante INT,
    IN p_id_historial  INT,
    IN p_id_estado     INT,
    IN p_fecha         DATE,
    IN p_hora          TIME,
    IN p_es_insert     TINYINT
)
BEGIN
    DECLARE v_est_hist INT DEFAULT NULL;
    DECLARE v_inicio DATE;
    DECLARE v_fin DATE;
    DECLARE v_anio INT;
    DECLARE v_jornada INT;
    DECLARE v_estado_est INT;
    DECLARE v_motivo VARCHAR(120);
    DECLARE v_ahora DATETIME;

    SELECT h.ID_estudiante, h.Fecha_inicio, h.Fecha_fin, gs.Anio, gs.ID_jornada
      INTO v_est_hist, v_inicio, v_fin, v_anio, v_jornada
      FROM Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
     WHERE h.ID_historial = p_id_historial;

    IF v_est_hist IS NULL OR v_est_hist <> p_id_estudiante THEN
        CALL prv_error('La inscripción indicada no pertenece al estudiante.');
    END IF;
    IF p_fecha < v_inicio OR p_fecha > COALESCE(v_fin, fn_fin_anio(v_anio)) OR YEAR(p_fecha) <> v_anio THEN
        CALL prv_error('La fecha está fuera de la inscripción del estudiante.');
    END IF;

    SET v_ahora = fn_ahora();
    IF p_fecha > DATE(v_ahora)
       OR (p_fecha = DATE(v_ahora) AND p_hora IS NOT NULL
           AND p_hora > ADDTIME(TIME(v_ahora), '00:05:00')) THEN
        CALL prv_error('No se puede registrar asistencia con fecha u hora futura.');
    END IF;

    IF p_es_insert = 1 THEN
        SELECT Estado INTO v_estado_est FROM Estudiante WHERE ID_estudiante = p_id_estudiante;
        IF v_estado_est <> 1 THEN
            CALL prv_error('No se puede registrar asistencia a un estudiante inactivo.');
        END IF;

        SET v_motivo = fn_motivo_dia_no_lectivo(v_jornada, p_fecha);
        IF v_motivo IS NOT NULL THEN
            CALL prv_error(CONCAT('El ', p_fecha, ' no es día lectivo: ', v_motivo, '.'));
        END IF;
    END IF;

    -- Suspendido solo en días de una suspensión disciplinaria vigente y
    -- Justificado en días de un permiso justificado vigente; en esos días no
    -- se registra Presente ni Tarde.
    IF p_id_estado = 4 AND NOT EXISTS (SELECT 1 FROM Suspension_estudiante
                                        WHERE ID_suspension = fn_suspension_en_fecha(p_id_estudiante, p_fecha)
                                          AND Tipo = 'Disciplinaria') THEN
        CALL prv_error('Solo un día de una suspensión vigente puede quedar Suspendido.');
    END IF;
    IF p_id_estado = 5 AND NOT EXISTS (SELECT 1 FROM Suspension_estudiante
                                        WHERE ID_suspension = fn_suspension_en_fecha(p_id_estudiante, p_fecha)
                                          AND Tipo = 'Justificada') THEN
        CALL prv_error('Solo un día de un permiso justificado vigente puede quedar Justificado.');
    END IF;
    IF p_es_insert = 1 AND p_id_estado IN (1, 2)
       AND fn_suspension_en_fecha(p_id_estudiante, p_fecha) IS NOT NULL THEN
        CALL prv_error(IF((SELECT Tipo FROM Suspension_estudiante
                            WHERE ID_suspension = fn_suspension_en_fecha(p_id_estudiante, p_fecha)) = 'Justificada',
                          'El estudiante tiene un permiso justificado ese día.',
                          'El estudiante está suspendido ese día.'));
    END IF;

    IF p_id_estado IN (1, 2) AND NOT (fn_estado_por_hora(v_jornada, p_hora) <=> p_id_estado)
       AND NOT (p_id_estado = 1 AND p_hora IS NOT NULL
                AND EXISTS (SELECT 1 FROM Justificacion_inasistencia
                             WHERE ID_asistencia = p_id_asistencia
                               AND Estado_justificacion = 2)) THEN
        CALL prv_error('El estado no corresponde a la hora registrada según el horario de la jornada.');
    END IF;
END$$

-- [Protección + Integridad] Asistencia ----------------------------------
DROP TRIGGER IF EXISTS trg_asistencia_bi$$
CREATE TRIGGER trg_asistencia_bi BEFORE INSERT ON Asistencia FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Asistencia');
    SET NEW.Observacion = NULLIF(TRIM(NEW.Observacion), '');
    CALL prv_validar_asistencia(NULL, NEW.ID_estudiante, NEW.ID_historial, NEW.ID_estado,
                                NEW.Fecha, NEW.Hora, 1);
END$$

-- En una corrección no se exige estudiante activo (se pueden corregir
-- asistencias de estudiantes ya retirados) ni se revalida el calendario.
DROP TRIGGER IF EXISTS trg_asistencia_bu$$
CREATE TRIGGER trg_asistencia_bu BEFORE UPDATE ON Asistencia FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Asistencia');
    IF NEW.ID_estudiante <> OLD.ID_estudiante OR NEW.ID_historial <> OLD.ID_historial
       OR NEW.Fecha <> OLD.Fecha OR NEW.Usuario_registro <> OLD.Usuario_registro THEN
        CALL prv_error('El estudiante, la inscripción, la fecha y el usuario de registro no se pueden cambiar.');
    END IF;
    SET NEW.Observacion = NULLIF(TRIM(NEW.Observacion), '');
    CALL prv_validar_asistencia(OLD.ID_asistencia, NEW.ID_estudiante, NEW.ID_historial, NEW.ID_estado,
                                NEW.Fecha, NEW.Hora, 0);
END$$

DROP TRIGGER IF EXISTS trg_asistencia_bd$$
CREATE TRIGGER trg_asistencia_bd BEFORE DELETE ON Asistencia FOR EACH ROW
BEGIN
    CALL prv_error('Las asistencias no se eliminan; use sp_corregir_asistencia.');
END$$

-- [Protección + Integridad] Justificacion_inasistencia -------------------
DROP TRIGGER IF EXISTS trg_justificacion_bi$$
CREATE TRIGGER trg_justificacion_bi BEFORE INSERT ON Justificacion_inasistencia FOR EACH ROW
BEGIN
    DECLARE v_estado_asistencia INT DEFAULT NULL;

    CALL prv_exigir_contexto('Justificacion_inasistencia');

    IF NEW.Estado_justificacion <> 1 THEN
        CALL prv_error('Toda justificación inicia como Pendiente.');
    END IF;

    SELECT ID_estado INTO v_estado_asistencia FROM Asistencia WHERE ID_asistencia = NEW.ID_asistencia;
    IF v_estado_asistencia IS NULL THEN
        CALL prv_error('La asistencia indicada no existe.');
    END IF;
    IF v_estado_asistencia IN (1, 4, 5) THEN
        CALL prv_error('Solo se pueden justificar ausencias o llegadas tarde.');
    END IF;
END$$

-- Solo se permite resolver una justificación Pendiente; lo demás es inmutable.
DROP TRIGGER IF EXISTS trg_justificacion_bu$$
CREATE TRIGGER trg_justificacion_bu BEFORE UPDATE ON Justificacion_inasistencia FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Justificacion_inasistencia');

    IF NEW.ID_asistencia <> OLD.ID_asistencia OR NEW.Tipo_justificacion <> OLD.Tipo_justificacion
       OR NEW.Descripcion <> OLD.Descripcion
       OR NOT (NEW.Documento_respaldo_url <=> OLD.Documento_respaldo_url)
       OR NEW.Usuario_solicitante <> OLD.Usuario_solicitante
       OR NEW.Fecha_registro <> OLD.Fecha_registro THEN
        CALL prv_error('Los datos de una justificación no se pueden modificar.');
    END IF;
    IF OLD.Estado_justificacion <> 1 THEN
        CALL prv_error('Una justificación resuelta no se puede modificar.');
    END IF;
    IF NEW.Estado_justificacion NOT IN (2, 3) THEN
        CALL prv_error('Una justificación pendiente solo puede aprobarse o rechazarse.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_justificacion_bd$$
CREATE TRIGGER trg_justificacion_bd BEFORE DELETE ON Justificacion_inasistencia FOR EACH ROW
BEGIN
    CALL prv_error('Las justificaciones no se eliminan.');
END$$

-- [Protección] Cierre_asistencia ----------------------------------------
DROP TRIGGER IF EXISTS trg_cierre_bi$$
CREATE TRIGGER trg_cierre_bi BEFORE INSERT ON Cierre_asistencia FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Cierre_asistencia');
END$$

DROP TRIGGER IF EXISTS trg_cierre_bu$$
CREATE TRIGGER trg_cierre_bu BEFORE UPDATE ON Cierre_asistencia FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Cierre_asistencia');
    IF NEW.ID_jornada <> OLD.ID_jornada OR NEW.Fecha <> OLD.Fecha THEN
        CALL prv_error('No se puede cambiar la jornada o la fecha de un cierre.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_cierre_bd$$
CREATE TRIGGER trg_cierre_bd BEFORE DELETE ON Cierre_asistencia FOR EACH ROW
BEGIN
    CALL prv_error('Los cierres de asistencia no se eliminan.');
END$$

-- [Protección + Integridad] Actitudinal_est -----------------------------
-- Nace con 10. Un cambio de punteo solo es válido si coincide con el
-- último movimiento de la bitácora (anterior = punteo viejo, nuevo = punteo
-- nuevo): no hay cambio de puntos sin bitácora.
DROP TRIGGER IF EXISTS trg_actitudinal_bi$$
CREATE TRIGGER trg_actitudinal_bi BEFORE INSERT ON Actitudinal_est FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Actitudinal_est');
    IF NEW.Punteo_actual <> 10 THEN
        CALL prv_error('Todo punteo actitudinal inicia el bimestre con 10 puntos.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_actitudinal_bu$$
CREATE TRIGGER trg_actitudinal_bu BEFORE UPDATE ON Actitudinal_est FOR EACH ROW
BEGIN
    DECLARE v_anterior DECIMAL(4,2) DEFAULT NULL;
    DECLARE v_nuevo DECIMAL(4,2) DEFAULT NULL;

    CALL prv_exigir_contexto('Actitudinal_est');

    IF NEW.ID_estudiante <> OLD.ID_estudiante OR NEW.ID_periodo <> OLD.ID_periodo THEN
        CALL prv_error('No se puede cambiar el estudiante o el bimestre de un punteo.');
    END IF;

    IF NEW.Punteo_actual <> OLD.Punteo_actual THEN
        SELECT Punteo_anterior, Punteo_nuevo INTO v_anterior, v_nuevo
          FROM Bitacora_actitudinal
         WHERE ID_actitudinal = OLD.ID_actitudinal
         ORDER BY ID_bitacora DESC
         LIMIT 1;

        IF v_anterior IS NULL OR v_anterior <> OLD.Punteo_actual OR v_nuevo <> NEW.Punteo_actual THEN
            CALL prv_error('Cambio de punteo sin movimiento de bitácora que lo respalde.');
        END IF;
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_actitudinal_bd$$
CREATE TRIGGER trg_actitudinal_bd BEFORE DELETE ON Actitudinal_est FOR EACH ROW
BEGIN
    CALL prv_error('Los punteos actitudinales no se eliminan.');
END$$

-- [Protección + Integridad] Solicitud_actitudinal -----------------------
DROP TRIGGER IF EXISTS trg_solicitud_bi$$
CREATE TRIGGER trg_solicitud_bi BEFORE INSERT ON Solicitud_actitudinal FOR EACH ROW
BEGIN
    DECLARE v_est_hist INT DEFAULT NULL;
    DECLARE v_inicio DATE;
    DECLARE v_fin DATE;
    DECLARE v_anio INT;
    DECLARE v_jornada INT;
    DECLARE v_estado_cat INT DEFAULT NULL;
    DECLARE v_min DECIMAL(4,2);
    DECLARE v_max DECIMAL(4,2);

    CALL prv_exigir_contexto('Solicitud_actitudinal');

    IF NEW.Estado_solicitud <> 1 THEN
        CALL prv_error('Toda solicitud actitudinal inicia como Pendiente.');
    END IF;
    IF NEW.Fecha_incidencia > fn_hoy() THEN
        CALL prv_error('La fecha de la incidencia no puede ser futura.');
    END IF;

    SELECT h.ID_estudiante, h.Fecha_inicio, h.Fecha_fin, gs.Anio, gs.ID_jornada
      INTO v_est_hist, v_inicio, v_fin, v_anio, v_jornada
      FROM Historial_estudiante h
      JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
     WHERE h.ID_historial = NEW.ID_historial;

    IF v_est_hist IS NULL OR v_est_hist <> NEW.ID_estudiante THEN
        CALL prv_error('La inscripción indicada no pertenece al estudiante.');
    END IF;
    IF NEW.Fecha_incidencia < v_inicio OR NEW.Fecha_incidencia > COALESCE(v_fin, fn_fin_anio(v_anio)) THEN
        CALL prv_error('La fecha de la incidencia está fuera de la inscripción del estudiante.');
    END IF;
    IF NOT (fn_periodo_de_fecha(v_jornada, NEW.Fecha_incidencia) <=> NEW.ID_periodo) THEN
        CALL prv_error('El bimestre no corresponde a la fecha de la incidencia en la jornada del estudiante.');
    END IF;

    SELECT Estado, Puntos_min, Puntos_max INTO v_estado_cat, v_min, v_max
      FROM Categoria_incidencia_actitudinal WHERE ID_categoria = NEW.ID_categoria;
    IF v_estado_cat IS NULL OR v_estado_cat <> 1 THEN
        CALL prv_error('La categoría no existe o está inactiva.');
    END IF;
    IF NEW.Puntos < v_min OR NEW.Puntos > v_max THEN
        CALL prv_error('Los puntos están fuera del rango de la categoría.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_solicitud_bu$$
CREATE TRIGGER trg_solicitud_bu BEFORE UPDATE ON Solicitud_actitudinal FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Solicitud_actitudinal');

    IF NEW.ID_estudiante <> OLD.ID_estudiante OR NEW.ID_historial <> OLD.ID_historial
       OR NEW.ID_periodo <> OLD.ID_periodo OR NEW.ID_categoria <> OLD.ID_categoria
       OR NEW.Puntos <> OLD.Puntos OR NEW.Fecha_incidencia <> OLD.Fecha_incidencia
       OR NEW.Descripcion <> OLD.Descripcion OR NEW.Usuario_solicitante <> OLD.Usuario_solicitante
       OR NEW.Fecha_solicitud <> OLD.Fecha_solicitud THEN
        CALL prv_error('Los datos de una solicitud actitudinal no se pueden modificar.');
    END IF;
    IF OLD.Estado_solicitud <> 1 THEN
        CALL prv_error('Una solicitud resuelta no se puede modificar.');
    END IF;
    IF NEW.Estado_solicitud NOT IN (2, 3) THEN
        CALL prv_error('Una solicitud pendiente solo puede aprobarse o rechazarse.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_solicitud_bd$$
CREATE TRIGGER trg_solicitud_bd BEFORE DELETE ON Solicitud_actitudinal FOR EACH ROW
BEGIN
    CALL prv_error('Las solicitudes actitudinales no se eliminan.');
END$$

-- [Protección + Integridad] Bitacora_actitudinal (solo inserción) -------
-- El movimiento debe partir del punteo vigente y corresponder a una
-- solicitud APROBADA del mismo estudiante y bimestre, con sus mismos
-- puntos y el tipo (suma/resta) de su categoría.
DROP TRIGGER IF EXISTS trg_bitacora_bi$$
CREATE TRIGGER trg_bitacora_bi BEFORE INSERT ON Bitacora_actitudinal FOR EACH ROW
BEGIN
    DECLARE v_est INT DEFAULT NULL;
    DECLARE v_periodo INT;
    DECLARE v_punteo DECIMAL(4,2);
    DECLARE v_sol_est INT DEFAULT NULL;
    DECLARE v_sol_periodo INT;
    DECLARE v_sol_puntos DECIMAL(4,2);
    DECLARE v_sol_estado INT;
    DECLARE v_tipo VARCHAR(5);

    CALL prv_exigir_contexto('Bitacora_actitudinal');

    SELECT ID_estudiante, ID_periodo, Punteo_actual INTO v_est, v_periodo, v_punteo
      FROM Actitudinal_est WHERE ID_actitudinal = NEW.ID_actitudinal;
    IF v_est IS NULL THEN
        CALL prv_error('El punteo actitudinal indicado no existe.');
    END IF;
    IF NEW.Punteo_anterior <> v_punteo THEN
        CALL prv_error('El punteo anterior no coincide con el punteo vigente.');
    END IF;

    SELECT s.ID_estudiante, s.ID_periodo, s.Puntos, s.Estado_solicitud, c.Tipo_movimiento
      INTO v_sol_est, v_sol_periodo, v_sol_puntos, v_sol_estado, v_tipo
      FROM Solicitud_actitudinal s
      JOIN Categoria_incidencia_actitudinal c ON c.ID_categoria = s.ID_categoria
     WHERE s.ID_solicitud = NEW.ID_solicitud;

    IF v_sol_est IS NULL OR v_sol_estado <> 2 THEN
        CALL prv_error('El movimiento debe corresponder a una solicitud aprobada.');
    END IF;
    IF v_sol_est <> v_est OR v_sol_periodo <> v_periodo
       OR v_sol_puntos <> NEW.Puntos OR v_tipo <> NEW.Tipo_movimiento THEN
        CALL prv_error('El movimiento no coincide con la solicitud aprobada.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_bitacora_bu$$
CREATE TRIGGER trg_bitacora_bu BEFORE UPDATE ON Bitacora_actitudinal FOR EACH ROW
BEGIN
    CALL prv_error('La bitácora actitudinal no se puede modificar.');
END$$

DROP TRIGGER IF EXISTS trg_bitacora_bd$$
CREATE TRIGGER trg_bitacora_bd BEFORE DELETE ON Bitacora_actitudinal FOR EACH ROW
BEGIN
    CALL prv_error('La bitácora actitudinal no se puede eliminar.');
END$$

-- [Protección] Estado_asistencia (catálogo fijo) -------------------------
DROP TRIGGER IF EXISTS trg_estado_asistencia_bi$$
CREATE TRIGGER trg_estado_asistencia_bi BEFORE INSERT ON Estado_asistencia FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Estado_asistencia');
END$$

DROP TRIGGER IF EXISTS trg_estado_asistencia_bu$$
CREATE TRIGGER trg_estado_asistencia_bu BEFORE UPDATE ON Estado_asistencia FOR EACH ROW
BEGIN
    CALL prv_error('El catálogo de estados de asistencia es fijo.');
END$$

DROP TRIGGER IF EXISTS trg_estado_asistencia_bd$$
CREATE TRIGGER trg_estado_asistencia_bd BEFORE DELETE ON Estado_asistencia FOR EACH ROW
BEGIN
    CALL prv_error('El catálogo de estados de asistencia es fijo.');
END$$

-- [Protección + Integridad] Suspension_estudiante ------------------------
-- Solo la escriben sp_registrar_suspension y sp_levantar_suspension. Lo
-- registrado no cambia: un levantamiento solo adelanta Fecha_fin o anula.
DROP TRIGGER IF EXISTS trg_suspension_bi$$
CREATE TRIGGER trg_suspension_bi BEFORE INSERT ON Suspension_estudiante FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Suspension_estudiante');
    SET NEW.Comentario = TRIM(NEW.Comentario);
    IF NEW.Estado <> 1 OR NEW.Motivo_levantamiento IS NOT NULL THEN
        CALL prv_error('Una suspensión se registra vigente; para levantarla use sp_levantar_suspension.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_suspension_bu$$
CREATE TRIGGER trg_suspension_bu BEFORE UPDATE ON Suspension_estudiante FOR EACH ROW
BEGIN
    CALL prv_exigir_contexto('Suspension_estudiante');
    IF NEW.ID_estudiante <> OLD.ID_estudiante OR NEW.ID_historial <> OLD.ID_historial
       OR NEW.ID_periodo <> OLD.ID_periodo OR NOT (NEW.ID_solicitud <=> OLD.ID_solicitud)
       OR NEW.Tipo <> OLD.Tipo OR NOT (NEW.Motivo <=> OLD.Motivo)
       OR NEW.Fecha_inicio <> OLD.Fecha_inicio OR NEW.Fecha_fin_original <> OLD.Fecha_fin_original
       OR NEW.Comentario <> OLD.Comentario OR NEW.Usuario_registro <> OLD.Usuario_registro
       OR NEW.Fecha_registro <> OLD.Fecha_registro THEN
        CALL prv_error('Los datos de una suspensión registrada no se pueden cambiar.');
    END IF;
    IF OLD.Estado = 2 THEN
        CALL prv_error('La suspensión está anulada.');
    END IF;
    IF NEW.Fecha_fin > OLD.Fecha_fin THEN
        CALL prv_error('Una suspensión no se alarga; registre otra.');
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_suspension_bd$$
CREATE TRIGGER trg_suspension_bd BEFORE DELETE ON Suspension_estudiante FOR EACH ROW
BEGIN
    CALL prv_error('Las suspensiones no se eliminan; use sp_levantar_suspension.');
END$$

DELIMITER ;
