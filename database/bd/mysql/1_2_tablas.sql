-- =====================================================================
-- 1. SETUP
-- =====================================================================

DROP DATABASE IF EXISTS asistencia_qr;

CREATE DATABASE asistencia_qr
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE asistencia_qr;

-- La conexión usa la misma intercalación que la base (la de Laravel por defecto).
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Los procedimientos y triggers guardan el sql_mode vigente al crearse. Se fija un modo estricto para que se comporten igual en cualquier servidor.
SET SESSION sql_mode =
    'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
-- Las FK se crean en la sección 3, por eso no hace falta desactivar FOREIGN_KEY_CHECKS en ningún momento.

-- =====================================================================
-- 2. TABLAS
--    Solo columnas, PK, NOT NULL y DEFAULT. UNIQUE, CHECK y FK van en la
--    sección 3; los índices adicionales en la sección 4.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 2.1 Calendario académico
-- ---------------------------------------------------------------------

-- Año académico, existe para que Grado_seccion y Periodo_acad apunten a un año real mediante FK. Solo lo crea sp_crear_anio_academico.
CREATE TABLE Ciclo_escolar (
    Anio            YEAR        NOT NULL,
    Fecha_creacion  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_ciclo_escolar PRIMARY KEY (Anio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bimestre del año (1 a 4). No guarda fechas: las fechas dependen de la jornada y viven en Periodo_jornada.
CREATE TABLE Periodo_acad (
    ID_periodo      INT              NOT NULL AUTO_INCREMENT,
    Anio            YEAR             NOT NULL,
    Unidad          TINYINT UNSIGNED NOT NULL,
    Fecha_creacion  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_periodo_acad PRIMARY KEY (ID_periodo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jornada con su horario. Hora_inicio + Tolerancia_min decide Presente o Tarde; el escaneo se acepta desde Hora_inicio - Anticipacion_min y hasta antes de Hora_fin. 
-- Al llegar Hora_fin se generan las ausencias.
CREATE TABLE Jornada (
    ID_jornada          INT               NOT NULL AUTO_INCREMENT,
    Nombre_jornada      VARCHAR(50)       NOT NULL,
    Hora_inicio         TIME              NOT NULL,
    Hora_fin            TIME              NOT NULL,
    Tolerancia_min      SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    Anticipacion_min    SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    Fecha_creacion      DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP
                                          ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_jornada PRIMARY KEY (ID_jornada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Días de la semana con clases por jornada. 1 = Lunes, 2 = Martes, 3 = Miércoles, 4 = Jueves, 5 = Viernes, 6 = Sábado, 7 = Domingo  (es como WEEKDAY(fecha) + 1).
CREATE TABLE Jornada_dia (
    ID_jornada_dia  INT              NOT NULL AUTO_INCREMENT,
    ID_jornada      INT              NOT NULL,
    Dia_semana      TINYINT UNSIGNED NOT NULL,
    Activo          TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- 1 activo, 2 inactivo
    CONSTRAINT pk_jornada_dia PRIMARY KEY (ID_jornada_dia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fechas de cada bimestre para cada jornada. Las fechas quedan NULL hasta que sp_configurar_bimestres_jornada configura los 4 bimestres.
CREATE TABLE Periodo_jornada (
    ID_periodo_jornada  INT      NOT NULL AUTO_INCREMENT,
    ID_periodo          INT      NOT NULL,
    ID_jornada          INT      NOT NULL,
    Fecha_inicio        DATE     NULL,
    Fecha_fin           DATE     NULL,
    Fecha_creacion      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                                 ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_periodo_jornada PRIMARY KEY (ID_periodo_jornada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reemplaza a Suspencion_jornada. Guarda feriados y suspensiones extraordinarias por jornada. Un registro de una jornada no afecta a otra.
CREATE TABLE Dia_no_laborable_jornada (
    ID_dia_no_laborable INT              NOT NULL AUTO_INCREMENT,
    ID_jornada          INT              NOT NULL,
    Fecha               DATE             NOT NULL,
    Tipo                VARCHAR(10)      NOT NULL DEFAULT 'FERIADO',  -- FERIADO | SUSPENSION
    Motivo              VARCHAR(255)     NOT NULL,
    Estado              TINYINT UNSIGNED NOT NULL DEFAULT 1,          -- 1 vigente, 2 anulado
    -- Rastro de la anulación (lo llena sp_anular_dia_no_laborable). Los tres
    -- son obligatorios cuando Estado = 2. Si el día se vuelve a registrar
    -- (reactivación), se conservan como la última anulación.
    -- Quién puede anular (solo Administradores) lo valida el backend; la
    -- base guarda el usuario que recibe.
    Motivo_anulacion    VARCHAR(255)     NULL,
    Usuario_anulacion   VARCHAR(100)     NULL,
    Fecha_anulacion     DATETIME         NULL,
    Fecha_creacion      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_dia_no_laborable PRIMARY KEY (ID_dia_no_laborable)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2.2 Personas y catálogos
-- ---------------------------------------------------------------------
-- Estudiante 
CREATE TABLE Estudiante (
    ID_estudiante       INT              NOT NULL AUTO_INCREMENT,
    Nombre              VARCHAR(50)      NOT NULL,
    Apellido            VARCHAR(50)      NOT NULL,
    Codigo_personal     VARCHAR(20)      NOT NULL,
    Estado              TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- 1 activo, 2 inactivo
    Fecha_creacion      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_estudiante PRIMARY KEY (ID_estudiante)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE Docente_guia (
    ID_docente          INT              NOT NULL AUTO_INCREMENT,
    Codigo_docente      VARCHAR(20)      NOT NULL,
    Nombre              VARCHAR(50)      NOT NULL,
    Apellido            VARCHAR(50)      NOT NULL,
    Telefono            VARCHAR(15)      NULL,
    Correo              VARCHAR(254)     NULL,                 -- antes VARCHAR(30)
    Estado              TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- 1 activo, 2 inactivo
    Fecha_ingreso       DATE             NULL,
    -- Usuario del sistema (users.id de Laravel) que es este docente. NULL
    -- si el docente no tiene acceso al sistema. Un usuario es docente si
    -- aparece aquí, sin importar su rol. La FK hacia users la crea la
    -- migración de Laravel, porque users no existe al cargar este script.
    ID_usuario          BIGINT UNSIGNED  NULL,
    Fecha_creacion      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_docente_guia PRIMARY KEY (ID_docente)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PRE: Preprimaria (grados 1-3), PRI: Primaria (1-6), BAS: Básico (1-3), DIV: Diversificado (1-3, equivalen a 4to, 5to y 6to, y requiere carrera).
CREATE TABLE Nivel_academico (
    ID_nivel        INT          NOT NULL AUTO_INCREMENT,
    Codigo_nivel    VARCHAR(10)  NOT NULL,
    Nombre_nivel    VARCHAR(30)  NOT NULL,
    CONSTRAINT pk_nivel_academico PRIMARY KEY (ID_nivel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Solo carreras de Diversificado.
CREATE TABLE Carrera (
    ID_carrera      INT              NOT NULL AUTO_INCREMENT,
    Nombre_carrera  VARCHAR(60)      NOT NULL,
    Estado          TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- 1 activa, 2 inactiva
    CONSTRAINT pk_carrera PRIMARY KEY (ID_carrera)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catálogo fijo: 1 Presente, 2 Tarde, 3 Ausente, 4 Suspendido, 5 Justificado. Los procedimientos usan estos ID, por eso la tabla está protegida contra cambios.
CREATE TABLE Estado_asistencia (
    ID_estado       INT          NOT NULL,
    Nombre_estado   VARCHAR(15)  NOT NULL,
    CONSTRAINT pk_estado_asistencia PRIMARY KEY (ID_estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2.3 Estructura académica
-- ---------------------------------------------------------------------

-- Sección de un AÑO
-- ID_carrera_key: un UNIQUE de MySQL trata cada NULL como distinto, así que sin esta columna se podría duplicar "1ro Primaria A Matutina 2026" con carrera NULL. 
-- La columna convierte NULL en 0 para que el UNIQUE funcione.
CREATE TABLE Grado_seccion (
    ID_gradoseccion     INT              NOT NULL AUTO_INCREMENT,
    Anio                YEAR             NOT NULL,
    ID_nivel            INT              NOT NULL,
    Grado               TINYINT UNSIGNED NOT NULL,
    Seccion             VARCHAR(5)       NOT NULL,
    ID_jornada          INT              NOT NULL,
    ID_carrera          INT              NULL,
    ID_carrera_key      INT GENERATED ALWAYS AS (IFNULL(ID_carrera, 0)) STORED,
    Fecha_creacion      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_grado_seccion PRIMARY KEY (ID_gradoseccion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Docente guía de una sección en un rango de fechas.
-- Estado: 1 Activa, 2 Finalizada, 3 Programada, 4 Cancelada.
-- 1, 2 y 3 se derivan de las fechas -fn_estado_asignacion- y se mantienen sincronizados. 4 es una marca explícita para programaciones anuladas.
CREATE TABLE Asignacion_docente (
    ID_asignacion       INT              NOT NULL AUTO_INCREMENT,
    ID_gradoseccion     INT              NOT NULL,
    ID_docente          INT              NOT NULL,
    Fecha_inicio        DATE             NOT NULL,
    Fecha_fin           DATE             NULL,       -- NULL = hasta el 31/12 del año de la sección
    Motivo_cambio       VARCHAR(255)     NULL,
    Estado              TINYINT UNSIGNED NOT NULL DEFAULT 3,
    Fecha_creacion      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_asignacion_docente PRIMARY KEY (ID_asignacion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permanencia del estudiante en una sección. 
-- Cada inscripción, traslado o reingreso crea una fila nueva; las anteriores solo se cierran.
-- Nombre_completo, Codigo_personal, Grado_seccion_texto y Nombre_jornada son FOTOGRAFÍAS HISTÓRICAS tomadas al crear la fila y nunca se sobrescriben.
-- Abierto_key permite como máximo una fila abierta (Fecha_fin NULL) por estudiante mediante UNIQUE.
CREATE TABLE Historial_estudiante (
    ID_historial        INT          NOT NULL AUTO_INCREMENT,
    ID_estudiante       INT          NOT NULL,
    ID_gradoseccion     INT          NOT NULL,
    Nombre_completo     VARCHAR(120) NOT NULL,
    Codigo_personal     VARCHAR(20)  NOT NULL,
    Grado_seccion_texto VARCHAR(150) NOT NULL,
    Nombre_jornada      VARCHAR(50)  NOT NULL,
    Fecha_inicio        DATE         NOT NULL,
    Fecha_fin           DATE         NULL,           -- NULL = vigente hasta el 31/12 del año
    Tipo_ingreso        VARCHAR(12)  NOT NULL,       -- INSCRIPCION | TRASLADO | REINGRESO
    Observacion_ingreso VARCHAR(255) NULL,
    Usuario_registro    VARCHAR(100) NOT NULL,
    Tipo_salida         VARCHAR(12)  NULL,           -- TRASLADO | RETIRO | FIN_CICLO
    Motivo_salida       VARCHAR(255) NULL,
    Usuario_cierre      VARCHAR(100) NULL,
    Abierto_key         INT GENERATED ALWAYS AS
                        (CASE WHEN Fecha_fin IS NULL THEN ID_estudiante END) STORED,
    Fecha_creacion      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_historial_estudiante PRIMARY KEY (ID_historial)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 2.4 Asistencia
-- ---------------------------------------------------------------------

-- Un registro por estudiante y dia. Presente/Tarde lo registra el backend con sp_registrar_asistencia; Ausente lo genera automático al llegar Jornada.Hora_fin (Metodo_registro = 'Sistema').
-- ID_historial congela la sección/jornada del día (redundancia controlada:
-- ID_estudiante se repite para poder exigir UNIQUE(ID_estudiante, Fecha)).
CREATE TABLE Asistencia (
    ID_asistencia       INT NOT NULL AUTO_INCREMENT,
    ID_estudiante       INT NOT NULL,
    ID_historial        INT NOT NULL,
    ID_estado           INT NOT NULL,
    Fecha               DATE NOT NULL,
    Hora                TIME NULL,           -- NULL solo si Ausente
    Metodo_registro     VARCHAR(10)  NOT NULL,       -- QR | Manual | Sistema
    Observacion         VARCHAR(255) NULL,
    Usuario_registro    VARCHAR(100) NOT NULL,
    Usuario_correccion  VARCHAR(100) NULL,
    Motivo_correccion   VARCHAR(255) NULL,
    Fecha_correccion    DATETIME NULL,
    Fecha_creacion      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_asistencia PRIMARY KEY (ID_asistencia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Solicitud de justificación de una ausencia o tardanza.
-- Estado: 1 Pendiente (por defecto), 2 Aprobada, 3 Rechazada.
-- Activa_key permite como máximo UNA justificación no rechazada por asistencia; tras un rechazo se puede volver a solicitar.
CREATE TABLE Justificacion_inasistencia (
    ID_justificacion       INT NOT NULL AUTO_INCREMENT,
    ID_asistencia          INT NOT NULL,
    Tipo_justificacion     VARCHAR(50) NOT NULL,   -- Ej.: Cita médica, Enfermedad
    Descripcion            TEXT NOT NULL,
    Documento_respaldo_url VARCHAR(500) NULL,
    Estado_justificacion   TINYINT UNSIGNED NOT NULL DEFAULT 1,
    Usuario_solicitante    VARCHAR(100) NOT NULL,
    Fecha_registro         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Usuario_resolucion     VARCHAR(100) NULL,
    Fecha_resolucion       DATETIME NULL,
    Comentario_resolucion  VARCHAR(255) NULL,
    Activa_key             INT GENERATED ALWAYS AS
                           (CASE WHEN Estado_justificacion IN (1, 2) THEN ID_asistencia END) STORED,
    Fecha_actualizacion    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                                            ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_justificacion_inasistencia PRIMARY KEY (ID_justificacion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Control del cierre diario por jornada. Hace idempotente la generación de ausencias y permite recuperar días pendientes si el servidor estuvo apagado.
CREATE TABLE Cierre_asistencia (
    ID_cierre           INT NOT NULL AUTO_INCREMENT,
    ID_jornada          INT NOT NULL,
    Fecha               DATE NOT NULL,
    Ausencias_generadas INT UNSIGNED NOT NULL DEFAULT 0,
    Usuario_cierre      VARCHAR(100) NOT NULL,
    Fecha_cierre        DATETIME NOT NULL,
    CONSTRAINT pk_cierre_asistencia PRIMARY KEY (ID_cierre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2.5 Control actitudinal
-- ---------------------------------------------------------------------

-- Categorías de incidencia. Tipo_movimiento se DERIVA de Nivel_severidad (columna generada): RECONOCIMIENTO suma, el resto resta. 
-- Así no puede existir una combinación inválida como SUMA-GRAVE.
-- Puntos_min/Puntos_max definen cuántos puntos admite la categoría (iguales = puntos fijos).
CREATE TABLE Categoria_incidencia_actitudinal (
    ID_categoria        INT              NOT NULL AUTO_INCREMENT,
    Nombre_categoria    VARCHAR(100)     NOT NULL,
    Nivel_severidad     VARCHAR(20)      NOT NULL,   -- RECONOCIMIENTO | MENOR | MODERADA | GRAVE
    Tipo_movimiento     VARCHAR(5) GENERATED ALWAYS AS
                        (CASE WHEN Nivel_severidad = 'RECONOCIMIENTO' THEN 'SUMA' ELSE 'RESTA' END) STORED,
    Puntos_min          DECIMAL(4,2)     NOT NULL,
    Puntos_max          DECIMAL(4,2)     NOT NULL,
    Descripcion         VARCHAR(255)     NULL,
    Estado              TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- 1 activa, 2 inactiva
    Fecha_creacion      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_categoria_actitudinal PRIMARY KEY (ID_categoria)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Punteo vigente del estudiante en un bimestre. Nace con 10 puntos.
CREATE TABLE Actitudinal_est (
    ID_actitudinal      INT          NOT NULL AUTO_INCREMENT,
    ID_estudiante       INT          NOT NULL,
    ID_periodo          INT          NOT NULL,
    Punteo_actual       DECIMAL(4,2) NOT NULL DEFAULT 10.00,
    Fecha_creacion      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Fecha_actualizacion DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_actitudinal_est PRIMARY KEY (ID_actitudinal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Solicitud de cambio de punteo. No modifica puntos al crearse: solo al aprobarse (sp_resolver_incidencia_actitudinal) se aplica el movimiento.
-- Estado: 1 Pendiente, 2 Aprobada, 3 Rechazada.
CREATE TABLE Solicitud_actitudinal (
    ID_solicitud          INT              NOT NULL AUTO_INCREMENT,
    ID_estudiante         INT              NOT NULL,
    ID_historial          INT              NOT NULL,   -- sección/jornada el día de la incidencia
    ID_periodo            INT              NOT NULL,   -- bimestre de la incidencia
    ID_categoria          INT              NOT NULL,
    Puntos                DECIMAL(4,2)     NOT NULL,
    Fecha_incidencia      DATE             NOT NULL,
    Descripcion           VARCHAR(500)     NOT NULL,
    Usuario_solicitante   VARCHAR(100)     NOT NULL,
    Fecha_solicitud       DATETIME         NOT NULL,
    Estado_solicitud      TINYINT UNSIGNED NOT NULL DEFAULT 1,
    Usuario_resolucion    VARCHAR(100)     NULL,
    Fecha_resolucion      DATETIME         NULL,
    Comentario_resolucion VARCHAR(255)     NULL,
    Fecha_actualizacion   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                           ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_solicitud_actitudinal PRIMARY KEY (ID_solicitud)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Movimiento aplicado al punteo. Una fila por solicitud aprobada.
-- Solo se inserta; nunca se modifica ni se borra.
-- Tipo_movimiento es una fotografía de la categoría al aprobar.
CREATE TABLE Bitacora_actitudinal (
    ID_bitacora         INT          NOT NULL AUTO_INCREMENT,
    ID_actitudinal      INT          NOT NULL,
    ID_solicitud        INT          NOT NULL,
    Tipo_movimiento     VARCHAR(5)   NOT NULL,       -- SUMA | RESTA
    Puntos              DECIMAL(4,2) NOT NULL,
    Punteo_anterior     DECIMAL(4,2) NOT NULL,
    Punteo_nuevo        DECIMAL(4,2) NOT NULL,
    Comentario          VARCHAR(500) NOT NULL,
    Usuario_responsable VARCHAR(100) NOT NULL,
    Fecha_movimiento    DATETIME     NOT NULL,
    CONSTRAINT pk_bitacora_actitudinal PRIMARY KEY (ID_bitacora)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2.6 Suspensiones de estudiantes
-- ---------------------------------------------------------------------

-- Suspensión de un estudiante por un rango de días dentro de UN bimestre
-- de su jornada. Hay dos tipos:
--   Disciplinaria: por una falta (opcionalmente desde una incidencia
--     aprobada). Empieza hoy o después; sus días lectivos se cierran como
--     Suspendido.
--   Justificada: un permiso por una razón válida (Motivo: Médico, Familiar
--     u Otro). Puede ser de fechas pasadas, de hoy o futuras; sus días
--     lectivos quedan Justificado, y las ausencias ya registradas en el
--     rango pasan a Justificado.
-- Los días Suspendido y Justificado no cuentan en las métricas.
-- Se registran con sp_registrar_suspension. No se borran: sp_levantar_suspension adelanta
-- el regreso (Fecha_fin) o, si aún no empezó, la anula (Estado = 2).
-- Fecha_fin_original conserva la fecha de fin con que se registró.
-- ID_historial y ID_periodo congelan la sección y el bimestre al registrar.
CREATE TABLE Suspension_estudiante (
    ID_suspension         INT              NOT NULL AUTO_INCREMENT,
    ID_estudiante         INT              NOT NULL,
    ID_historial          INT              NOT NULL,
    ID_periodo            INT              NOT NULL,
    ID_solicitud          INT              NULL,         -- incidencia que la originó (opcional)
    Tipo                  VARCHAR(15)      NOT NULL DEFAULT 'Disciplinaria',  -- Disciplinaria | Justificada
    Motivo                VARCHAR(20)      NULL,         -- solo Justificada: Médico | Familiar | Otro
    Fecha_inicio          DATE             NOT NULL,
    Fecha_fin             DATE             NOT NULL,
    Fecha_fin_original    DATE             NOT NULL,
    Comentario            VARCHAR(500)     NOT NULL,
    Estado                TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- 1 vigente, 2 anulada
    Usuario_registro      VARCHAR(100)     NOT NULL,
    Fecha_registro        DATETIME         NOT NULL,
    -- Rastro del levantamiento o la anulación (sp_levantar_suspension).
    Motivo_levantamiento  VARCHAR(255)     NULL,
    Usuario_levantamiento VARCHAR(100)     NULL,
    Fecha_levantamiento   DATETIME         NULL,
    Fecha_actualizacion   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                           ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_suspension_estudiante PRIMARY KEY (ID_suspension)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
