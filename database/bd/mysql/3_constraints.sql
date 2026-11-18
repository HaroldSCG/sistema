-- =====================================================================
-- 3. CONSTRAINTS
--    Todas las FK usan ON UPDATE RESTRICT y ON DELETE RESTRICT: las PK son
--    AUTO_INCREMENT (no cambian) y ningún borrado debe arrastrar historia.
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

ALTER TABLE Ciclo_escolar
    ADD CONSTRAINT chk_ciclo_anio CHECK (Anio BETWEEN 2000 AND 2100);

ALTER TABLE Periodo_acad
    ADD CONSTRAINT uk_periodo_anio_unidad UNIQUE (Anio, Unidad),
    ADD CONSTRAINT chk_periodo_unidad CHECK (Unidad BETWEEN 1 AND 4),
    ADD CONSTRAINT fk_periodo_ciclo
        FOREIGN KEY (Anio) REFERENCES Ciclo_escolar (Anio)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Jornada
    ADD CONSTRAINT uk_jornada_nombre UNIQUE (Nombre_jornada),
    ADD CONSTRAINT chk_jornada_nombre CHECK (CHAR_LENGTH(TRIM(Nombre_jornada)) > 0),
    ADD CONSTRAINT chk_jornada_rango_horas
        CHECK (Hora_inicio >= '00:00:00' AND Hora_fin <= '23:59:59'),
    ADD CONSTRAINT chk_jornada_horas CHECK (Hora_fin > Hora_inicio),
    ADD CONSTRAINT chk_jornada_tolerancia
        CHECK (Tolerancia_min <= 180
               AND ADDTIME(Hora_inicio, SEC_TO_TIME(Tolerancia_min * 60)) < Hora_fin),
    ADD CONSTRAINT chk_jornada_anticipacion
        CHECK (Anticipacion_min <= 240
               AND TIME_TO_SEC(Hora_inicio) >= Anticipacion_min * 60);

ALTER TABLE Jornada_dia
    ADD CONSTRAINT uk_jornada_dia UNIQUE (ID_jornada, Dia_semana),
    ADD CONSTRAINT chk_jornada_dia CHECK (Dia_semana BETWEEN 1 AND 7),
    ADD CONSTRAINT chk_jornada_dia_activo CHECK (Activo IN (1, 2)),
    ADD CONSTRAINT fk_jornada_dia_jornada
        FOREIGN KEY (ID_jornada) REFERENCES Jornada (ID_jornada)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Periodo_jornada
    ADD CONSTRAINT uk_periodo_jornada UNIQUE (ID_periodo, ID_jornada),
    ADD CONSTRAINT chk_periodo_jornada_fechas
        CHECK ((Fecha_inicio IS NULL AND Fecha_fin IS NULL)
               OR (Fecha_inicio IS NOT NULL AND Fecha_fin IS NOT NULL)),
    ADD CONSTRAINT chk_periodo_jornada_rango
        CHECK (Fecha_inicio IS NULL OR Fecha_fin >= Fecha_inicio),
    ADD CONSTRAINT fk_periodo_jornada_periodo
        FOREIGN KEY (ID_periodo) REFERENCES Periodo_acad (ID_periodo)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_periodo_jornada_jornada
        FOREIGN KEY (ID_jornada) REFERENCES Jornada (ID_jornada)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Dia_no_laborable_jornada
    ADD CONSTRAINT uk_dia_no_laborable UNIQUE (ID_jornada, Fecha),
    ADD CONSTRAINT chk_dia_no_laborable_tipo CHECK (Tipo IN ('FERIADO', 'SUSPENSION')),
    ADD CONSTRAINT chk_dia_no_laborable_estado CHECK (Estado IN (1, 2)),
    ADD CONSTRAINT chk_dia_no_laborable_motivo CHECK (CHAR_LENGTH(TRIM(Motivo)) > 0),
    -- Rastro de anulación: los tres datos juntos (o ninguno), sin textos vacíos.
    ADD CONSTRAINT chk_dia_no_laborable_anulacion
        CHECK ((Motivo_anulacion IS NULL AND Usuario_anulacion IS NULL AND Fecha_anulacion IS NULL)
               OR (Motivo_anulacion IS NOT NULL AND Usuario_anulacion IS NOT NULL
                   AND Fecha_anulacion IS NOT NULL
                   AND CHAR_LENGTH(TRIM(Motivo_anulacion)) > 0
                   AND CHAR_LENGTH(TRIM(Usuario_anulacion)) > 0)),
    -- Todo día anulado tiene su rastro.
    ADD CONSTRAINT chk_dia_no_laborable_anulado
        CHECK (Estado = 1 OR Motivo_anulacion IS NOT NULL),
    ADD CONSTRAINT fk_dia_no_laborable_jornada
        FOREIGN KEY (ID_jornada) REFERENCES Jornada (ID_jornada)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Estudiante
    ADD CONSTRAINT uk_estudiante_codigo UNIQUE (Codigo_personal),
    ADD CONSTRAINT chk_estudiante_estado CHECK (Estado IN (1, 2)),
    ADD CONSTRAINT chk_estudiante_nombre CHECK (CHAR_LENGTH(TRIM(Nombre)) > 0),
    ADD CONSTRAINT chk_estudiante_apellido CHECK (CHAR_LENGTH(TRIM(Apellido)) > 0),
    ADD CONSTRAINT chk_estudiante_codigo CHECK (CHAR_LENGTH(TRIM(Codigo_personal)) > 0);

ALTER TABLE Docente_guia
    ADD CONSTRAINT uk_docente_codigo UNIQUE (Codigo_docente),
    -- Un usuario corresponde a lo sumo a un docente (varios NULL permitidos).
    ADD CONSTRAINT uk_docente_usuario UNIQUE (ID_usuario),
    ADD CONSTRAINT chk_docente_estado CHECK (Estado IN (1, 2)),
    ADD CONSTRAINT chk_docente_nombre CHECK (CHAR_LENGTH(TRIM(Nombre)) > 0),
    ADD CONSTRAINT chk_docente_apellido CHECK (CHAR_LENGTH(TRIM(Apellido)) > 0),
    ADD CONSTRAINT chk_docente_codigo CHECK (CHAR_LENGTH(TRIM(Codigo_docente)) > 0),
    ADD CONSTRAINT chk_docente_telefono
        CHECK (Telefono IS NULL OR CHAR_LENGTH(TRIM(Telefono)) > 0),
    ADD CONSTRAINT chk_docente_correo
        CHECK (Correo IS NULL
               OR REGEXP_LIKE(Correo, '^[^@[:space:]]+@[^@[:space:]]+\\.[^@[:space:]]+$'));

ALTER TABLE Nivel_academico
    ADD CONSTRAINT uk_nivel_codigo UNIQUE (Codigo_nivel),
    ADD CONSTRAINT uk_nivel_nombre UNIQUE (Nombre_nivel),
    ADD CONSTRAINT chk_nivel_codigo CHECK (Codigo_nivel IN ('PRE', 'PRI', 'BAS', 'DIV')),
    ADD CONSTRAINT chk_nivel_nombre CHECK (CHAR_LENGTH(TRIM(Nombre_nivel)) > 0);

ALTER TABLE Carrera
    ADD CONSTRAINT uk_carrera_nombre UNIQUE (Nombre_carrera),
    ADD CONSTRAINT chk_carrera_estado CHECK (Estado IN (1, 2)),
    ADD CONSTRAINT chk_carrera_nombre CHECK (CHAR_LENGTH(TRIM(Nombre_carrera)) > 0);

ALTER TABLE Estado_asistencia
    ADD CONSTRAINT uk_estado_asistencia_nombre UNIQUE (Nombre_estado),
    ADD CONSTRAINT chk_estado_asistencia_valores
        CHECK ((ID_estado = 1 AND Nombre_estado = 'Presente')
               OR (ID_estado = 2 AND Nombre_estado = 'Tarde')
               OR (ID_estado = 3 AND Nombre_estado = 'Ausente')
               OR (ID_estado = 4 AND Nombre_estado = 'Suspendido')
               OR (ID_estado = 5 AND Nombre_estado = 'Justificado'));

ALTER TABLE Grado_seccion
    ADD CONSTRAINT uk_gradoseccion
        UNIQUE (Anio, ID_nivel, Grado, Seccion, ID_jornada, ID_carrera_key),
    ADD CONSTRAINT chk_gradoseccion_grado CHECK (Grado BETWEEN 1 AND 6),
    ADD CONSTRAINT chk_gradoseccion_seccion CHECK (CHAR_LENGTH(TRIM(Seccion)) > 0),
    ADD CONSTRAINT fk_gradoseccion_ciclo
        FOREIGN KEY (Anio) REFERENCES Ciclo_escolar (Anio)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_gradoseccion_nivel
        FOREIGN KEY (ID_nivel) REFERENCES Nivel_academico (ID_nivel)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_gradoseccion_jornada
        FOREIGN KEY (ID_jornada) REFERENCES Jornada (ID_jornada)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    -- ID_carrera es columna base de una columna generada STORED: MySQL no
    -- permite CASCADE/SET NULL en esta FK. RESTRICT es además lo deseado.
    ADD CONSTRAINT fk_gradoseccion_carrera
        FOREIGN KEY (ID_carrera) REFERENCES Carrera (ID_carrera)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Asignacion_docente
    ADD CONSTRAINT chk_asignacion_estado CHECK (Estado IN (1, 2, 3, 4)),
    ADD CONSTRAINT chk_asignacion_fechas
        CHECK (Fecha_fin IS NULL OR Fecha_fin >= Fecha_inicio),
    -- Toda asignación con fecha de fin o cancelada lleva motivo. Una sin
    -- fecha de fin termina el 31/12 y el mantenimiento la formaliza con el
    -- motivo 'Finalización del ciclo escolar'.
    ADD CONSTRAINT chk_asignacion_motivo
        CHECK ((Fecha_fin IS NULL AND Estado <> 4)
               OR (Motivo_cambio IS NOT NULL AND CHAR_LENGTH(TRIM(Motivo_cambio)) > 0)),
    ADD CONSTRAINT fk_asignacion_gradoseccion
        FOREIGN KEY (ID_gradoseccion) REFERENCES Grado_seccion (ID_gradoseccion)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_asignacion_docente
        FOREIGN KEY (ID_docente) REFERENCES Docente_guia (ID_docente)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Historial_estudiante
    ADD CONSTRAINT uk_historial_abierto UNIQUE (Abierto_key),
    ADD CONSTRAINT chk_historial_fechas
        CHECK (Fecha_fin IS NULL OR Fecha_fin >= Fecha_inicio),
    ADD CONSTRAINT chk_historial_tipo_ingreso
        CHECK (Tipo_ingreso IN ('INSCRIPCION', 'TRASLADO', 'REINGRESO')),
    ADD CONSTRAINT chk_historial_tipo_salida
        CHECK (Tipo_salida IS NULL OR Tipo_salida IN ('TRASLADO', 'RETIRO', 'FIN_CICLO')),
    -- Abierto: sin datos de salida. Cerrado: fecha, tipo y usuario de cierre.
    ADD CONSTRAINT chk_historial_cierre
        CHECK ((Fecha_fin IS NULL AND Tipo_salida IS NULL
                AND Motivo_salida IS NULL AND Usuario_cierre IS NULL)
               OR (Fecha_fin IS NOT NULL AND Tipo_salida IS NOT NULL
                   AND Usuario_cierre IS NOT NULL)),
    ADD CONSTRAINT chk_historial_motivo_salida
        CHECK (Tipo_salida IS NULL OR Tipo_salida = 'FIN_CICLO'
               OR (Motivo_salida IS NOT NULL AND CHAR_LENGTH(TRIM(Motivo_salida)) > 0)),
    ADD CONSTRAINT chk_historial_usuario
        CHECK (CHAR_LENGTH(TRIM(Usuario_registro)) > 0),
    ADD CONSTRAINT fk_historial_estudiante
        FOREIGN KEY (ID_estudiante) REFERENCES Estudiante (ID_estudiante)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_historial_gradoseccion
        FOREIGN KEY (ID_gradoseccion) REFERENCES Grado_seccion (ID_gradoseccion)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Asistencia
    ADD CONSTRAINT uk_asistencia_estudiante_fecha UNIQUE (ID_estudiante, Fecha),
    ADD CONSTRAINT chk_asistencia_metodo
        CHECK (Metodo_registro IN ('QR', 'Manual', 'Sistema')),
    ADD CONSTRAINT chk_asistencia_hora
        CHECK ((ID_estado IN (3, 4, 5) AND Hora IS NULL)
               OR (ID_estado IN (1, 2) AND Hora IS NOT NULL)),
    -- Sistema genera las ausencias y los días Suspendido y Justificado al
    -- cerrar el día (o al registrar un permiso justificado).
    ADD CONSTRAINT chk_asistencia_sistema
        CHECK (Metodo_registro <> 'Sistema' OR ID_estado IN (3, 4, 5)),
    ADD CONSTRAINT chk_asistencia_suspendido
        CHECK (ID_estado NOT IN (4, 5) OR Metodo_registro = 'Sistema'),
    ADD CONSTRAINT chk_asistencia_observacion
        CHECK (Observacion IS NULL OR CHAR_LENGTH(TRIM(Observacion)) > 0),
    ADD CONSTRAINT chk_asistencia_usuario
        CHECK (CHAR_LENGTH(TRIM(Usuario_registro)) > 0),
    ADD CONSTRAINT chk_asistencia_correccion
        CHECK ((Usuario_correccion IS NULL AND Fecha_correccion IS NULL
                AND Motivo_correccion IS NULL)
               OR (Usuario_correccion IS NOT NULL AND Fecha_correccion IS NOT NULL
                   AND Motivo_correccion IS NOT NULL)),
    ADD CONSTRAINT fk_asistencia_estudiante
        FOREIGN KEY (ID_estudiante) REFERENCES Estudiante (ID_estudiante)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_asistencia_historial
        FOREIGN KEY (ID_historial) REFERENCES Historial_estudiante (ID_historial)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_asistencia_estado
        FOREIGN KEY (ID_estado) REFERENCES Estado_asistencia (ID_estado)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Justificacion_inasistencia
    ADD CONSTRAINT uk_justificacion_activa UNIQUE (Activa_key),
    ADD CONSTRAINT chk_justificacion_estado CHECK (Estado_justificacion IN (1, 2, 3)),
    ADD CONSTRAINT chk_justificacion_tipo CHECK (CHAR_LENGTH(TRIM(Tipo_justificacion)) > 0),
    ADD CONSTRAINT chk_justificacion_descripcion CHECK (CHAR_LENGTH(TRIM(Descripcion)) > 0),
    ADD CONSTRAINT chk_justificacion_documento
        CHECK (Documento_respaldo_url IS NULL OR CHAR_LENGTH(TRIM(Documento_respaldo_url)) > 0),
    ADD CONSTRAINT chk_justificacion_solicitante
        CHECK (CHAR_LENGTH(TRIM(Usuario_solicitante)) > 0),
    -- Pendiente: sin resolución. Aprobada/Rechazada: quién y cuándo.
    ADD CONSTRAINT chk_justificacion_resolucion
        CHECK ((Estado_justificacion = 1 AND Usuario_resolucion IS NULL
                AND Fecha_resolucion IS NULL AND Comentario_resolucion IS NULL)
               OR (Estado_justificacion IN (2, 3) AND Usuario_resolucion IS NOT NULL
                   AND Fecha_resolucion IS NOT NULL)),
    ADD CONSTRAINT chk_justificacion_rechazo
        CHECK (Estado_justificacion <> 3
               OR (Comentario_resolucion IS NOT NULL
                   AND CHAR_LENGTH(TRIM(Comentario_resolucion)) > 0)),
    ADD CONSTRAINT fk_justificacion_asistencia
        FOREIGN KEY (ID_asistencia) REFERENCES Asistencia (ID_asistencia)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Cierre_asistencia
    ADD CONSTRAINT uk_cierre_jornada_fecha UNIQUE (ID_jornada, Fecha),
    ADD CONSTRAINT chk_cierre_usuario CHECK (CHAR_LENGTH(TRIM(Usuario_cierre)) > 0),
    ADD CONSTRAINT fk_cierre_jornada
        FOREIGN KEY (ID_jornada) REFERENCES Jornada (ID_jornada)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Categoria_incidencia_actitudinal
    ADD CONSTRAINT uk_categoria_nombre UNIQUE (Nombre_categoria),
    ADD CONSTRAINT chk_categoria_nombre CHECK (CHAR_LENGTH(TRIM(Nombre_categoria)) > 0),
    ADD CONSTRAINT chk_categoria_severidad
        CHECK (Nivel_severidad IN ('RECONOCIMIENTO', 'MENOR', 'MODERADA', 'GRAVE')),
    ADD CONSTRAINT chk_categoria_puntos
        CHECK (Puntos_min > 0 AND Puntos_max <= 10 AND Puntos_min <= Puntos_max),
    ADD CONSTRAINT chk_categoria_estado CHECK (Estado IN (1, 2));

ALTER TABLE Actitudinal_est
    ADD CONSTRAINT uk_actitudinal_estudiante_periodo UNIQUE (ID_estudiante, ID_periodo),
    ADD CONSTRAINT chk_actitudinal_punteo CHECK (Punteo_actual BETWEEN 0 AND 10),
    ADD CONSTRAINT fk_actitudinal_estudiante
        FOREIGN KEY (ID_estudiante) REFERENCES Estudiante (ID_estudiante)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_actitudinal_periodo
        FOREIGN KEY (ID_periodo) REFERENCES Periodo_acad (ID_periodo)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Solicitud_actitudinal
    ADD CONSTRAINT chk_solicitud_estado CHECK (Estado_solicitud IN (1, 2, 3)),
    ADD CONSTRAINT chk_solicitud_puntos CHECK (Puntos > 0 AND Puntos <= 10),
    ADD CONSTRAINT chk_solicitud_descripcion CHECK (CHAR_LENGTH(TRIM(Descripcion)) > 0),
    ADD CONSTRAINT chk_solicitud_usuario CHECK (CHAR_LENGTH(TRIM(Usuario_solicitante)) > 0),
    ADD CONSTRAINT chk_solicitud_resolucion
        CHECK ((Estado_solicitud = 1 AND Usuario_resolucion IS NULL
                AND Fecha_resolucion IS NULL AND Comentario_resolucion IS NULL)
               OR (Estado_solicitud IN (2, 3) AND Usuario_resolucion IS NOT NULL
                   AND Fecha_resolucion IS NOT NULL)),
    ADD CONSTRAINT chk_solicitud_rechazo
        CHECK (Estado_solicitud <> 3
               OR (Comentario_resolucion IS NOT NULL
                   AND CHAR_LENGTH(TRIM(Comentario_resolucion)) > 0)),
    ADD CONSTRAINT fk_solicitud_estudiante
        FOREIGN KEY (ID_estudiante) REFERENCES Estudiante (ID_estudiante)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_solicitud_historial
        FOREIGN KEY (ID_historial) REFERENCES Historial_estudiante (ID_historial)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_solicitud_periodo
        FOREIGN KEY (ID_periodo) REFERENCES Periodo_acad (ID_periodo)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_solicitud_categoria
        FOREIGN KEY (ID_categoria) REFERENCES Categoria_incidencia_actitudinal (ID_categoria)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Bitacora_actitudinal
    ADD CONSTRAINT uk_bitacora_solicitud UNIQUE (ID_solicitud),
    ADD CONSTRAINT chk_bitacora_tipo CHECK (Tipo_movimiento IN ('SUMA', 'RESTA')),
    ADD CONSTRAINT chk_bitacora_puntos CHECK (Puntos > 0 AND Puntos <= 10),
    ADD CONSTRAINT chk_bitacora_rango_anterior CHECK (Punteo_anterior BETWEEN 0 AND 10),
    ADD CONSTRAINT chk_bitacora_rango_nuevo CHECK (Punteo_nuevo BETWEEN 0 AND 10),
    -- El movimiento debe cuadrar: nuevo = anterior ± puntos.
    ADD CONSTRAINT chk_bitacora_aritmetica
        CHECK (Punteo_nuevo = Punteo_anterior
               + (CASE WHEN Tipo_movimiento = 'SUMA' THEN Puntos ELSE -Puntos END)),
    ADD CONSTRAINT chk_bitacora_comentario CHECK (CHAR_LENGTH(TRIM(Comentario)) > 0),
    ADD CONSTRAINT chk_bitacora_usuario CHECK (CHAR_LENGTH(TRIM(Usuario_responsable)) > 0),
    ADD CONSTRAINT fk_bitacora_actitudinal
        FOREIGN KEY (ID_actitudinal) REFERENCES Actitudinal_est (ID_actitudinal)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    ADD CONSTRAINT fk_bitacora_solicitud
        FOREIGN KEY (ID_solicitud) REFERENCES Solicitud_actitudinal (ID_solicitud)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

ALTER TABLE Suspension_estudiante
    ADD CONSTRAINT chk_suspension_fechas CHECK (Fecha_inicio <= Fecha_fin AND Fecha_fin <= Fecha_fin_original),
    ADD CONSTRAINT chk_suspension_mismo_anio CHECK (YEAR(Fecha_inicio) = YEAR(Fecha_fin_original)),
    ADD CONSTRAINT chk_suspension_estado CHECK (Estado IN (1, 2)),
    ADD CONSTRAINT chk_suspension_tipo
        CHECK ((Tipo = 'Disciplinaria' AND Motivo IS NULL)
               OR (Tipo = 'Justificada' AND Motivo IN ('Médico', 'Familiar', 'Otro') AND ID_solicitud IS NULL)),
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
