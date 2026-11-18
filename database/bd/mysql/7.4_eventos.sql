
-- ---------------------------------------------------------------------
-- 7.4 Eventos
--     Requieren event_scheduler = ON. Si estuviera apagado, los mismos
--     procedimientos pueden ejecutarse desde el scheduler de Laravel
--     (CALL sp_cerrar_asistencia_pendiente(); CALL sp_mantenimiento();).
-- ---------------------------------------------------------------------

-- Cierre automático de asistencia: cada minuto revisa qué jornadas ya
-- llegaron a Hora_fin y genera las ausencias del día (y de días atrasados).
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

DROP EVENT IF EXISTS ev_cerrar_asistencia;
CREATE EVENT ev_cerrar_asistencia
    ON SCHEDULE EVERY 1 MINUTE
    STARTS CURRENT_TIMESTAMP
    ON COMPLETION PRESERVE
    ENABLE
    COMMENT 'Genera las ausencias al llegar Jornada.Hora_fin'
    DO CALL sp_cerrar_asistencia_pendiente();

-- Mantenimiento: fin de ciclo, estados de asignaciones, punteos de 10.
-- Reemplaza a ev_finalizar_ciclo_escolar (que solo actuaba el 31/12 y
-- dependía de que el servidor estuviera encendido ese día).
DROP EVENT IF EXISTS ev_mantenimiento;
CREATE EVENT ev_mantenimiento
    ON SCHEDULE EVERY 1 HOUR
    STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE
    ON COMPLETION PRESERVE
    ENABLE
    COMMENT 'Fin de ciclo, sincronización de asignaciones y punteos iniciales'
    DO CALL sp_mantenimiento();

