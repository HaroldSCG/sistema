-- =====================================================================
-- 5. DATOS MAESTROS
--    Catálogos que el sistema necesita para funcionar. Se cargan antes de
--    crear los triggers; los CHECK y UNIQUE ya los validan.
-- =====================================================================

-- Los ID son fijos: los procedimientos usan 1, 2 y 3.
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

INSERT INTO Estado_asistencia (ID_estado, Nombre_estado) VALUES
    (1, 'Presente'),
    (2, 'Tarde'),
    (3, 'Ausente'),
    (4, 'Suspendido'),
    (5, 'Justificado');

INSERT INTO Nivel_academico (Codigo_nivel, Nombre_nivel) VALUES
    ('PRE', 'Preprimaria'),
    ('PRI', 'Primaria'),
    ('BAS', 'Básico'),
    ('DIV', 'Diversificado');

-- AJUSTAR: horarios de referencia. Cámbielos por los reales del colegio
-- antes de registrar asistencia (UPDATE Jornada ... está permitido).
INSERT INTO Jornada (Nombre_jornada, Hora_inicio, Hora_fin, Tolerancia_min, Anticipacion_min) VALUES
    ('Matutina',   '07:30:00', '12:30:00', 20, 60),
    ('Vespertina', '13:00:00', '18:00:00', 20, 60),
    ('Sabado',     '07:20:00', '16:00:00', 20, 60),
    ('Domingo',    '08:20:00', '16:00:00', 20, 60);

-- Días hábiles: Matutina y Vespertina de lunes a viernes; Sabado y Domingo
-- solo su día.
INSERT INTO Jornada_dia (ID_jornada, Dia_semana)
SELECT j.ID_jornada, d.Dia
FROM Jornada j
JOIN (SELECT 1 AS Dia UNION ALL SELECT 2 UNION ALL SELECT 3
      UNION ALL SELECT 4 UNION ALL SELECT 5) d
WHERE j.Nombre_jornada IN ('Matutina', 'Vespertina');

INSERT INTO Jornada_dia (ID_jornada, Dia_semana)
SELECT ID_jornada, 6 FROM Jornada WHERE Nombre_jornada = 'Sabado';

INSERT INTO Jornada_dia (ID_jornada, Dia_semana)
SELECT ID_jornada, 7 FROM Jornada WHERE Nombre_jornada = 'Domingo';

-- AJUSTAR: rangos de puntos de referencia. Cada categoría define cuántos
-- puntos admite una solicitud (mínimo = máximo para puntos fijos). Puede
-- agregar categorías más específicas (p. ej. "Uso de celular en clase").
INSERT INTO Categoria_incidencia_actitudinal
    (Nombre_categoria, Nivel_severidad, Puntos_min, Puntos_max, Descripcion)
VALUES
    ('Reconocimiento',            'RECONOCIMIENTO', 0.25,  2.00,
     'Conducta merecedora de recompensa.'),
    ('Corrección de incidencia',  'RECONOCIMIENTO', 0.25, 10.00,
     'Devuelve puntos restados por una incidencia aplicada incorrectamente.'),
    ('Falta menor',               'MENOR',          0.25,  1.00,
     'Incumplimientos menores corregibles mediante intervención ordinaria.'),
    ('Falta moderada',            'MODERADA',       1.00,  3.00,
     'Conductas que afectan la convivencia y requieren seguimiento.'),
    ('Falta grave',               'GRAVE',          3.00, 10.00,
     'Conductas de alto riesgo o violaciones serias de las normas.');
