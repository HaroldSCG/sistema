-- =====================================================================
-- 4. ÍNDICES
--    Solo los que sirven a una consulta concreta. Las FK cuya columna ya
--    es prefijo de un UNIQUE no necesitan índice adicional.
-- =====================================================================

-- Bimestre que contiene una fecha para una jornada (fn_periodo_de_fecha).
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

CREATE INDEX idx_periodo_jornada_fechas
    ON Periodo_jornada (ID_jornada, Fecha_inicio, Fecha_fin);

-- Secciones de una jornada en un año (cierre de asistencia, reportes).
CREATE INDEX idx_gradoseccion_jornada_anio
    ON Grado_seccion (ID_jornada, Anio);

-- Docente vigente de una sección por fecha y validación de traslapes.
CREATE INDEX idx_asignacion_seccion_fechas
    ON Asignacion_docente (ID_gradoseccion, Fecha_inicio, Fecha_fin);

-- Asignaciones de un docente (desactivación, listado por docente).
CREATE INDEX idx_asignacion_docente_estado
    ON Asignacion_docente (ID_docente, Estado);

-- Historial vigente de un estudiante en una fecha y traslapes.
CREATE INDEX idx_historial_estudiante_fechas
    ON Historial_estudiante (ID_estudiante, Fecha_inicio, Fecha_fin);

-- Estudiantes de una sección en una fecha (cierre de asistencia, listas).
CREATE INDEX idx_historial_seccion_fechas
    ON Historial_estudiante (ID_gradoseccion, Fecha_inicio, Fecha_fin);

-- Asistencias de una permanencia (métricas por sección/grado/jornada).
CREATE INDEX idx_asistencia_historial_fecha
    ON Asistencia (ID_historial, Fecha);

-- Panel diario: asistencias de una fecha por estado.
CREATE INDEX idx_asistencia_fecha_estado
    ON Asistencia (Fecha, ID_estado);

-- FK y búsqueda de justificaciones de una asistencia.
CREATE INDEX idx_justificacion_asistencia
    ON Justificacion_inasistencia (ID_asistencia);

-- Bandeja de justificaciones pendientes.
CREATE INDEX idx_justificacion_estado_fecha
    ON Justificacion_inasistencia (Estado_justificacion, Fecha_registro);

-- Solicitudes de un estudiante por bimestre.
CREATE INDEX idx_solicitud_estudiante_periodo
    ON Solicitud_actitudinal (ID_estudiante, ID_periodo);

-- Bandeja de solicitudes actitudinales pendientes.
CREATE INDEX idx_solicitud_estado_fecha
    ON Solicitud_actitudinal (Estado_solicitud, Fecha_solicitud);

-- Movimientos de un punteo en orden (último movimiento, historial).
CREATE INDEX idx_bitacora_actitudinal
    ON Bitacora_actitudinal (ID_actitudinal, ID_bitacora);

-- Suspensiones de un estudiante por fechas (cierre del día, registro de
-- asistencia, traslapes) y del bimestre (historial del módulo).
CREATE INDEX idx_suspension_estudiante_fechas
    ON Suspension_estudiante (ID_estudiante, Estado, Fecha_inicio, Fecha_fin);
CREATE INDEX idx_suspension_periodo
    ON Suspension_estudiante (ID_periodo, Fecha_inicio);
