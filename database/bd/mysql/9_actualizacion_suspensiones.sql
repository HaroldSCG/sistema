-- =====================================================================
-- 9. ACTUALIZACIÓN: SUSPENSIONES Y PERMISOS JUSTIFICADOS
--    Solo para una base que se instaló con scripts anteriores a las
--    suspensiones o a los permisos justificados. Una base nueva (scripts
--    1 a 8) ya trae todo esto y no lo necesita.
--
--    Agrega lo que falte: la tabla Suspension_estudiante con sus
--    restricciones e índices, sus columnas Tipo y Motivo, los estados de
--    asistencia 4 Suspendido y 5 Justificado y los CHECK de Asistencia que
--    los admiten. No modifica ninguna fila existente: las suspensiones que
--    ya existan quedan como Disciplinaria. Se puede ejecutar varias veces.
--
--    Lo más sencillo: php artisan bd:actualizar, que corre todo lo de
--    abajo sobre la base del .env (DB_DATABASE, DB_HOST, DB_USERNAME).
--    A mano, con la aplicación en mantenimiento (php artisan down) y
--    cambiando asistencia_qr por el nombre de su base:
--      mysql -u root -p asistencia_qr < 9_actualizacion_suspensiones.sql
--      mysql -u root -p asistencia_qr < 6_procedures_funciones.sql
--      mysql -u root -p asistencia_qr < 7_triggers.sql
--      mysql -u root -p asistencia_qr < 7.4_eventos.sql
--      mysql -u root -p asistencia_qr < 7.5_vistas.sql
--    Los scripts 6 a 7.5 borran y vuelven a crear cada rutina, trigger,
--    evento y vista con su texto actual; no tocan datos. Con Neo4j, además:
--      mysql -u root -p asistencia_qr < ../neo4j/database/mysql/mysql_exportacion_neo4j.sql
--      php artisan neo4j:sincronizar --completo
--    La sincronización completa instala en Neo4j los estados SUSPENDIDO y
--    JUSTIFICADO y carga el tipo y el motivo de cada suspensión.
-- =====================================================================

-- Cada script fija la intercalación y el modo de la sesión, así que se
-- pueden correr por separado (por ejemplo desde Workbench) y todo queda
-- igual. La base usa utf8mb4_unicode_ci como sus tablas y Laravel: los
-- procedimientos y triggers toman la intercalación de la base al crearse,
-- y con otra sus variables no se pueden comparar con las columnas
-- (error 1267, Illegal mix of collations).
ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET SESSION sql_mode =
    'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP PROCEDURE IF EXISTS tmp_cambiar_check;
DROP PROCEDURE IF EXISTS tmp_actualizar_suspensiones;

DELIMITER $$

-- Reemplaza un CHECK por su versión actual (lo crea si no existe).
CREATE PROCEDURE tmp_cambiar_check(IN p_tabla VARCHAR(64), IN p_nombre VARCHAR(64), IN p_condicion TEXT)
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = DATABASE()
                  AND TABLE_NAME = p_tabla
                  AND CONSTRAINT_NAME = p_nombre) THEN
        SET @tmp_sql = CONCAT('ALTER TABLE ', p_tabla, ' DROP CHECK ', p_nombre);
        PREPARE s FROM @tmp_sql;
        EXECUTE s;
        DEALLOCATE PREPARE s;
    END IF;

    SET @tmp_sql = CONCAT('ALTER TABLE ', p_tabla, ' ADD CONSTRAINT ', p_nombre, ' CHECK (', p_condicion, ')');
    PREPARE s FROM @tmp_sql;
    EXECUTE s;
    DEALLOCATE PREPARE s;
END$$

CREATE PROCEDURE tmp_actualizar_suspensiones()
BEGIN
    -- 1. Tabla, restricciones e índices (como en los scripts 1_2, 3 y 4).
    IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Suspension_estudiante') THEN
        CREATE TABLE Suspension_estudiante (
            ID_suspension         INT              NOT NULL AUTO_INCREMENT,
            ID_estudiante         INT              NOT NULL,
            ID_historial          INT              NOT NULL,
            ID_periodo            INT              NOT NULL,
            ID_solicitud          INT              NULL,
            Tipo                  VARCHAR(15)      NOT NULL DEFAULT 'Disciplinaria',
            Motivo                VARCHAR(20)      NULL,
            Fecha_inicio          DATE             NOT NULL,
            Fecha_fin             DATE             NOT NULL,
            Fecha_fin_original    DATE             NOT NULL,
            Comentario            VARCHAR(500)     NOT NULL,
            Estado                TINYINT UNSIGNED NOT NULL DEFAULT 1,
            Usuario_registro      VARCHAR(100)     NOT NULL,
            Fecha_registro        DATETIME         NOT NULL,
            Motivo_levantamiento  VARCHAR(255)     NULL,
            Usuario_levantamiento VARCHAR(100)     NULL,
            Fecha_levantamiento   DATETIME         NULL,
            Fecha_actualizacion   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                                   ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT pk_suspension_estudiante PRIMARY KEY (ID_suspension)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        ALTER TABLE Suspension_estudiante
            ADD CONSTRAINT chk_suspension_fechas CHECK (Fecha_inicio <= Fecha_fin AND Fecha_fin <= Fecha_fin_original),
            ADD CONSTRAINT chk_suspension_mismo_anio CHECK (YEAR(Fecha_inicio) = YEAR(Fecha_fin_original)),
            ADD CONSTRAINT chk_suspension_estado CHECK (Estado IN (1, 2)),
            ADD CONSTRAINT chk_suspension_comentario CHECK (CHAR_LENGTH(TRIM(Comentario)) > 0),
            ADD CONSTRAINT chk_suspension_usuario CHECK (CHAR_LENGTH(TRIM(Usuario_registro)) > 0),
            ADD CONSTRAINT chk_suspension_levantamiento
                CHECK ((Motivo_levantamiento IS NULL AND Usuario_levantamiento IS NULL AND Fecha_levantamiento IS NULL)
                       OR (Motivo_levantamiento IS NOT NULL AND Usuario_levantamiento IS NOT NULL AND Fecha_levantamiento IS NOT NULL)),
            ADD CONSTRAINT chk_suspension_anulada
                CHECK (Estado = 1 OR Motivo_levantamiento IS NOT NULL),
            ADD CONSTRAINT fk_suspension_estudiante
                FOREIGN KEY (ID_estudiante) REFERENCES Estudiante (ID_estudiante)
                ON UPDATE RESTRICT ON DELETE RESTRICT,
            ADD CONSTRAINT fk_suspension_historial
                FOREIGN KEY (ID_historial) REFERENCES Historial_estudiante (ID_historial)
                ON UPDATE RESTRICT ON DELETE RESTRICT,
            ADD CONSTRAINT fk_suspension_periodo
                FOREIGN KEY (ID_periodo) REFERENCES Periodo_acad (ID_periodo)
                ON UPDATE RESTRICT ON DELETE RESTRICT,
            ADD CONSTRAINT fk_suspension_solicitud
                FOREIGN KEY (ID_solicitud) REFERENCES Solicitud_actitudinal (ID_solicitud)
                ON UPDATE RESTRICT ON DELETE RESTRICT;

        CREATE INDEX idx_suspension_estudiante_fechas
            ON Suspension_estudiante (ID_estudiante, Estado, Fecha_inicio, Fecha_fin);
        CREATE INDEX idx_suspension_periodo
            ON Suspension_estudiante (ID_periodo, Fecha_inicio);
    END IF;

    -- 2. Tipo y Motivo en una tabla de suspensiones anterior a los permisos.
    --    Las filas existentes toman Disciplinaria por el DEFAULT.
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Suspension_estudiante'
                      AND COLUMN_NAME = 'Tipo') THEN
        ALTER TABLE Suspension_estudiante
            ADD COLUMN Tipo VARCHAR(15) NOT NULL DEFAULT 'Disciplinaria' AFTER ID_solicitud,
            ADD COLUMN Motivo VARCHAR(20) NULL AFTER Tipo;
    END IF;

    CALL tmp_cambiar_check('Suspension_estudiante', 'chk_suspension_tipo',
        '(Tipo = ''Disciplinaria'' AND Motivo IS NULL)
         OR (Tipo = ''Justificada'' AND Motivo IN (''Médico'', ''Familiar'', ''Otro'') AND ID_solicitud IS NULL)');

    -- 3. Estados 4 Suspendido y 5 Justificado. El catálogo está protegido:
    --    su trigger solo acepta la escritura con el contexto marcado.
    CALL tmp_cambiar_check('Estado_asistencia', 'chk_estado_asistencia_valores',
        '(ID_estado = 1 AND Nombre_estado = ''Presente'')
         OR (ID_estado = 2 AND Nombre_estado = ''Tarde'')
         OR (ID_estado = 3 AND Nombre_estado = ''Ausente'')
         OR (ID_estado = 4 AND Nombre_estado = ''Suspendido'')
         OR (ID_estado = 5 AND Nombre_estado = ''Justificado'')');

    SET @asistencia_qr_contexto = 'actualizacion_suspensiones';
    INSERT INTO Estado_asistencia (ID_estado, Nombre_estado)
    SELECT n.ID_estado, n.Nombre_estado
      FROM (SELECT 4 AS ID_estado, 'Suspendido' AS Nombre_estado
            UNION ALL SELECT 5, 'Justificado') n
     WHERE NOT EXISTS (SELECT 1 FROM Estado_asistencia e WHERE e.ID_estado = n.ID_estado);
    SET @asistencia_qr_contexto = NULL;

    -- 4. CHECK de Asistencia que admiten los dos estados (como en el script 3).
    --    Las filas existentes ya los cumplen.
    CALL tmp_cambiar_check('Asistencia', 'chk_asistencia_hora',
        '(ID_estado IN (3, 4, 5) AND Hora IS NULL) OR (ID_estado IN (1, 2) AND Hora IS NOT NULL)');
    CALL tmp_cambiar_check('Asistencia', 'chk_asistencia_sistema',
        'Metodo_registro <> ''Sistema'' OR ID_estado IN (3, 4, 5)');
    CALL tmp_cambiar_check('Asistencia', 'chk_asistencia_suspendido',
        'ID_estado NOT IN (4, 5) OR Metodo_registro = ''Sistema''');
END$$

DELIMITER ;

CALL tmp_actualizar_suspensiones();

DROP PROCEDURE tmp_actualizar_suspensiones;
DROP PROCEDURE tmp_cambiar_check;
