
-- ---------------------------------------------------------------------
-- 7.4 Eventos
--     Requieren event_scheduler = ON. Si estuviera apagado, los mismos
--     procedimientos pueden ejecutarse desde el scheduler de Laravel
--     (CALL sp_cerrar_asistencia_pendiente(); CALL sp_mantenimiento();).
-- ---------------------------------------------------------------------

-- Cierre automático de asistencia: cada minuto revisa qué jornadas ya
-- llegaron a Hora_fin y genera las ausencias del día (y de días atrasados).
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
CREATE EVENT ev_mantenimiento
    ON SCHEDULE EVERY 1 HOUR
    STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE
    ON COMPLETION PRESERVE
    ENABLE
    COMMENT 'Fin de ciclo, sincronización de asignaciones y punteos iniciales'
    DO CALL sp_mantenimiento();

