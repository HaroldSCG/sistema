// =====================================================================
// asistencia_qr · Neo4j · PRUEBAS DE PUNTA A PUNTA
// ---------------------------------------------------------------------
// Ejecutar SOLO sobre una instancia de Neo4j VACÍA (p. ej. una base nueva
// de Neo4j Desktop o un contenedor de prueba). Si encuentra nodos, la
// primera sentencia falla a propósito y no se modifica nada.
//
//     cypher-shell -u neo4j -p <clave> -f pruebas_neo4j.cypher
//
// Qué hace: crea el esquema, carga los datos de prueba con las mismas
// sentencias que usa el sincronizador (copiadas de lo que confirmó en una
// sincronización completa y otra incremental; de la incremental se repiten
// solo las filas que cambiaron), revisa la estructura del
// grafo y ejecuta cada consulta de métricas con parámetros fijos,
// comparando con valores calculados por separado desde MySQL; al final
// aplica la regla "justificación aprobada = PRESENTE" y la verifica. Cada
// comprobación queda como un nodo :PruebaResultado; las dos últimas
// sentencias muestran el resumen y el detalle.
//
// Reloj de las pruebas: hoy = 2026-10-01 a las 06:00 (se pasa en $p).
// Generado por generar_pruebas_neo4j.py; no editar a mano.
// (Ajustado a mano para la regla de justificaciones: columna
// presentesPorJustificacion en asistencia_metricas y sección 7.)
// =====================================================================

// 0. La base debe estar vacía

MATCH (n)
WITH count(n) AS nodos
RETURN CASE WHEN nodos = 0 THEN 'Base vacía: se ejecutan las pruebas'
            ELSE toString(date('ABORTADO: la base tiene ' + toString(nodos) + ' nodos; use una base vacía')) END AS verificacion;

// 1. Esquema

// =====================================================================
// asistencia_qr · Neo4j · ESQUEMA
// Neo4j 5.26 LTS o 2025.x (Community o Enterprise). Sin APOC ni GDS.
// ---------------------------------------------------------------------
// Ejecutar una vez sobre la base vacía (se puede repetir: todo usa
// IF NOT EXISTS o MERGE):
//     cypher-shell -u neo4j -p <clave> -f neo4j_esquema.cypher
//
// Neo4j es una réplica analítica de MySQL. MySQL sigue siendo la fuente
// de verdad: los nodos se crean y actualizan solo con el sincronizador
// (neo4j_sincronizacion.cypher) y se pueden reconstruir desde cero.
//
// Modelo (etiqueta {clave} -[RELACIÓN]-> etiqueta):
//   Anio {anio}                  -[SIGUIENTE]-> Anio
//   Bimestre {idPeriodo}         -[DEL_ANIO]-> Anio, -[SIGUIENTE]-> Bimestre
//   Jornada {idJornada}          -[TIENE_DIA]-> DiaJornada
//   DiaJornada {clave}           -[EN_BIMESTRE]-> Bimestre
//       + etiqueta DiaAcademico cuando el día es lectivo para la jornada
//   NivelAcademico {idNivel} <-[DEL_NIVEL]- Grado {clave}
//   Seccion {idGradoSeccion}     -[DE_GRADO]-> Grado, -[EN_JORNADA]-> Jornada,
//                                -[DE_CARRERA]-> Carrera, -[DEL_ANIO]-> Anio
//   Estudiante {idEstudiante}    -[TIENE_INSCRIPCION]-> Inscripcion -[EN_SECCION]-> Seccion
//   Estudiante                   -[TIENE_ASISTENCIA]-> Asistencia
//   Asistencia {idAsistencia}    -[EN_INSCRIPCION]-> Inscripcion, -[EN_DIA]-> DiaJornada,
//                                -[CON_ESTADO]-> EstadoAsistencia
//   Estudiante                   -[TIENE_ACTITUDINAL]-> Actitudinal -[DEL_BIMESTRE]-> Bimestre
//   Actitudinal {clave}          -[INCLUYE]-> Incidencia
//   Incidencia {idSolicitud}     -[DE_CATEGORIA]-> Categoria -[DE_CLASIFICACION]-> Clasificacion
//                                -[DE_MOVIMIENTO]-> Movimiento
//   Incidencia                   -[EN_INSCRIPCION]-> Inscripcion, -[EN_DIA]-> DiaJornada
//   Sincronizacion {paso}        (marca de agua de cada paso de carga)
// =====================================================================


// ---------------------------------------------------------------------
// 1. RESTRICCIONES DE UNICIDAD (disponibles en Community Edition)
//    Cada una crea su índice. Las claves son los ID de MySQL.
// ---------------------------------------------------------------------
CREATE CONSTRAINT anio_unico IF NOT EXISTS FOR (n:Anio) REQUIRE n.anio IS UNIQUE;

CREATE CONSTRAINT bimestre_unico IF NOT EXISTS FOR (n:Bimestre) REQUIRE n.idPeriodo IS UNIQUE;

CREATE CONSTRAINT jornada_unica IF NOT EXISTS FOR (n:Jornada) REQUIRE n.idJornada IS UNIQUE;

CREATE CONSTRAINT dia_jornada_unico IF NOT EXISTS FOR (n:DiaJornada) REQUIRE n.clave IS UNIQUE;

CREATE CONSTRAINT nivel_unico IF NOT EXISTS FOR (n:NivelAcademico) REQUIRE n.idNivel IS UNIQUE;

CREATE CONSTRAINT grado_unico IF NOT EXISTS FOR (n:Grado) REQUIRE n.clave IS UNIQUE;

CREATE CONSTRAINT carrera_unica IF NOT EXISTS FOR (n:Carrera) REQUIRE n.idCarrera IS UNIQUE;

CREATE CONSTRAINT seccion_unica IF NOT EXISTS FOR (n:Seccion) REQUIRE n.idGradoSeccion IS UNIQUE;

CREATE CONSTRAINT estudiante_unico IF NOT EXISTS FOR (n:Estudiante) REQUIRE n.idEstudiante IS UNIQUE;

CREATE CONSTRAINT inscripcion_unica IF NOT EXISTS FOR (n:Inscripcion) REQUIRE n.idHistorial IS UNIQUE;

CREATE CONSTRAINT asistencia_unica IF NOT EXISTS FOR (n:Asistencia) REQUIRE n.idAsistencia IS UNIQUE;

// Clave natural: un registro por estudiante y día (UNIQUE en MySQL).
CREATE CONSTRAINT asistencia_estudiante_dia IF NOT EXISTS FOR (n:Asistencia) REQUIRE n.clave IS UNIQUE;

CREATE CONSTRAINT estado_asistencia_unico IF NOT EXISTS FOR (n:EstadoAsistencia) REQUIRE n.codigo IS UNIQUE;

CREATE CONSTRAINT actitudinal_unico IF NOT EXISTS FOR (n:Actitudinal) REQUIRE n.clave IS UNIQUE;

CREATE CONSTRAINT incidencia_unica IF NOT EXISTS FOR (n:Incidencia) REQUIRE n.idSolicitud IS UNIQUE;

CREATE CONSTRAINT categoria_unica IF NOT EXISTS FOR (n:Categoria) REQUIRE n.idCategoria IS UNIQUE;

CREATE CONSTRAINT clasificacion_unica IF NOT EXISTS FOR (n:Clasificacion) REQUIRE n.codigo IS UNIQUE;

CREATE CONSTRAINT movimiento_unico IF NOT EXISTS FOR (n:Movimiento) REQUIRE n.codigo IS UNIQUE;

CREATE CONSTRAINT sincronizacion_unica IF NOT EXISTS FOR (n:Sincronizacion) REQUIRE n.paso IS UNIQUE;

// ---------------------------------------------------------------------
// 2. ÍNDICES
// ---------------------------------------------------------------------
// Días académicos de una jornada en un rango (registros esperados).
CREATE INDEX dia_academico_jornada_fecha IF NOT EXISTS FOR (n:DiaAcademico) ON (n.idJornada, n.fecha);

CREATE INDEX dia_jornada_jornada_fecha IF NOT EXISTS FOR (n:DiaJornada) ON (n.idJornada, n.fecha);

// Calendario de un año (sincronización).
CREATE INDEX dia_jornada_anio IF NOT EXISTS FOR (n:DiaJornada) ON (n.anio);

// Eventos por fecha (ventanas temporales).
CREATE INDEX asistencia_fecha IF NOT EXISTS FOR (n:Asistencia) ON (n.fecha);

CREATE INDEX incidencia_fecha IF NOT EXISTS FOR (n:Incidencia) ON (n.fecha);

// Búsquedas frecuentes.
CREATE INDEX estudiante_codigo IF NOT EXISTS FOR (n:Estudiante) ON (n.codigoPersonal);

CREATE INDEX seccion_anio IF NOT EXISTS FOR (n:Seccion) ON (n.anio);

// ---------------------------------------------------------------------
// 3. CATÁLOGOS FIJOS
//    Coinciden con MySQL: Estado_asistencia y las clasificaciones de
//    Categoria_incidencia_actitudinal.Nivel_severidad.
// ---------------------------------------------------------------------
UNWIND [
  {codigo: 'PRESENTE', idEstado: 1, nombre: 'Presente', descripcion: 'Registró su asistencia dentro de la tolerancia del inicio de clases.'},
  {codigo: 'TARDE',    idEstado: 2, nombre: 'Tarde',    descripcion: 'Registró su asistencia después de la tolerancia del inicio de clases.'},
  {codigo: 'AUSENTE',  idEstado: 3, nombre: 'Ausente',  descripcion: 'No se presentó a estudiar.'}
] AS x
MERGE (e:EstadoAsistencia {codigo: x.codigo})
SET e.idEstado = x.idEstado, e.nombre = x.nombre, e.descripcion = x.descripcion;

UNWIND [
  {codigo: 'SUMA',  nombre: 'Suma de puntos',  signo: 1},
  {codigo: 'RESTA', nombre: 'Resta de puntos', signo: -1}
] AS x
MERGE (m:Movimiento {codigo: x.codigo})
SET m.nombre = x.nombre, m.signo = x.signo;

UNWIND [
  {codigo: 'RECONOCIMIENTO', movimiento: 'SUMA',  orden: 1, nombre: 'Reconocimiento',
   descripcion: 'Conducta positiva o corrección de una incidencia aplicada incorrectamente.'},
  {codigo: 'MENOR',          movimiento: 'RESTA', orden: 2, nombre: 'Incidencia menor',
   descripcion: 'Incumplimiento menor, sin daño significativo, corregible con intervención ordinaria.'},
  {codigo: 'MODERADA',       movimiento: 'RESTA', orden: 3, nombre: 'Incidencia moderada',
   descripcion: 'Afecta la convivencia y requiere intervención y seguimiento del docente o coordinador.'},
  {codigo: 'GRAVE',          movimiento: 'RESTA', orden: 4, nombre: 'Incidencia grave',
   descripcion: 'Riesgo importante o violación seria de las normas; requiere intervención importante.'}
] AS x
MATCH (m:Movimiento {codigo: x.movimiento})
MERGE (c:Clasificacion {codigo: x.codigo})
SET c.nombre = x.nombre, c.orden = x.orden, c.descripcion = x.descripcion
MERGE (c)-[:DE_MOVIMIENTO]->(m);

// 2. Cargas: sincronización completa

// completa · anios (2 filas)

CALL () {
  UNWIND [{anio: '2025'}, {anio: '2026'}] AS r
  MERGE (a:Anio {anio: toInteger(r.anio)})
  WITH count(a) AS aplicadas
  CALL () {
    MATCH (a:Anio)
    WITH a ORDER BY a.anio
    WITH collect(a) AS anios
    UNWIND range(0, size(anios) - 2) AS k
    WITH anios[k] AS x, anios[k + 1] AS y
    WHERE y.anio = x.anio + 1
    MERGE (x)-[:SIGUIENTE]->(y)
  }
  RETURN 2 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 1, grupo: 'carga', caso: 'completa · anios (2 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · bimestres (8 filas)

CALL () {
  UNWIND [{idPeriodo: 1, anio: '2025', unidad: 1}, {idPeriodo: 2, anio: '2025', unidad: 2}, {idPeriodo: 3, anio: '2025', unidad: 3}, {idPeriodo: 4, anio: '2025', unidad: 4}, {idPeriodo: 5, anio: '2026', unidad: 1}, {idPeriodo: 6, anio: '2026', unidad: 2}, {idPeriodo: 7, anio: '2026', unidad: 3}, {idPeriodo: 8, anio: '2026', unidad: 4}] AS r
  MATCH (a:Anio {anio: toInteger(r.anio)})
  MERGE (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  SET b.anio = toInteger(r.anio),
      b.unidad = toInteger(r.unidad),
      b.nombre = 'Bimestre ' + toString(toInteger(r.unidad)) + ' ' + toString(toInteger(r.anio)),
      b.clave = toString(toInteger(r.anio)) + '-B' + toString(toInteger(r.unidad))
  MERGE (b)-[:DEL_ANIO]->(a)
  WITH count(b) AS aplicadas
  CALL () {
    MATCH (b:Bimestre)
    WITH b ORDER BY b.anio, b.unidad
    WITH collect(b) AS lista
    UNWIND range(0, size(lista) - 2) AS k
    WITH lista[k] AS x, lista[k + 1] AS y
    WHERE (y.anio = x.anio AND y.unidad = x.unidad + 1)
       OR (y.anio = x.anio + 1 AND x.unidad = 4 AND y.unidad = 1)
    MERGE (x)-[:SIGUIENTE]->(y)
  }
  RETURN 8 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 2, grupo: 'carga', caso: 'completa · bimestres (8 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · jornadas (4 filas)

CALL () {
  UNWIND [{idJornada: 1, nombre: 'Matutina', horaInicio: '07:00:00', horaFin: '12:30:00', toleranciaMin: 10, anticipacionMin: 60, diasHabiles: '1,2,3,4,5'}, {idJornada: 2, nombre: 'Vespertina', horaInicio: '13:00:00', horaFin: '18:00:00', toleranciaMin: 10, anticipacionMin: 60, diasHabiles: '1,2,3,4,5'}, {idJornada: 3, nombre: 'Sabado', horaInicio: '08:00:00', horaFin: '13:00:00', toleranciaMin: 10, anticipacionMin: 60, diasHabiles: '6'}, {idJornada: 4, nombre: 'Domingo', horaInicio: '08:00:00', horaFin: '13:00:00', toleranciaMin: 10, anticipacionMin: 60, diasHabiles: '7'}] AS r
  MERGE (j:Jornada {idJornada: toInteger(r.idJornada)})
  SET j.nombre = r.nombre,
      j.horaInicio = localtime(r.horaInicio),
      j.horaFin = localtime(r.horaFin),
      j.toleranciaMin = toInteger(r.toleranciaMin),
      j.anticipacionMin = toInteger(r.anticipacionMin),
      j.diasHabiles = [x IN split(coalesce(r.diasHabiles, ''), ',') WHERE x <> '' | toInteger(x)]
  WITH count(j) AS aplicadas
  RETURN 4 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 3, grupo: 'carga', caso: 'completa · jornadas (4 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · niveles (4 filas)

CALL () {
  UNWIND [{idNivel: 1, codigo: 'PRE', nombre: 'Preprimaria'}, {idNivel: 2, codigo: 'PRI', nombre: 'Primaria'}, {idNivel: 3, codigo: 'BAS', nombre: 'Básico'}, {idNivel: 4, codigo: 'DIV', nombre: 'Diversificado'}] AS r
  MERGE (n:NivelAcademico {idNivel: toInteger(r.idNivel)})
  SET n.codigo = r.codigo,
      n.nombre = r.nombre
  WITH count(n) AS aplicadas
  RETURN 4 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 4, grupo: 'carga', caso: 'completa · niveles (4 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · carreras (2 filas)

CALL () {
  UNWIND [{idCarrera: 1, nombre: 'Perito Contador', estado: 1}, {idCarrera: 2, nombre: 'Bachillerato en Computación', estado: 1}] AS r
  MERGE (c:Carrera {idCarrera: toInteger(r.idCarrera)})
  SET c.nombre = r.nombre,
      c.estado = CASE toInteger(r.estado) WHEN 1 THEN 'ACTIVA' ELSE 'INACTIVA' END
  WITH count(c) AS aplicadas
  RETURN 2 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 5, grupo: 'carga', caso: 'completa · carreras (2 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · categorias (5 filas)

CALL () {
  UNWIND [{idCategoria: 1, nombre: 'Reconocimiento', clasificacion: 'RECONOCIMIENTO', movimiento: 'SUMA', puntosMin: '0.25', puntosMax: '2.00', estado: 1}, {idCategoria: 2, nombre: 'Corrección de incidencia', clasificacion: 'RECONOCIMIENTO', movimiento: 'SUMA', puntosMin: '0.25', puntosMax: '10.00', estado: 1}, {idCategoria: 3, nombre: 'Falta menor', clasificacion: 'MENOR', movimiento: 'RESTA', puntosMin: '0.25', puntosMax: '1.00', estado: 1}, {idCategoria: 4, nombre: 'Falta moderada', clasificacion: 'MODERADA', movimiento: 'RESTA', puntosMin: '1.00', puntosMax: '3.00', estado: 1}, {idCategoria: 5, nombre: 'Falta grave', clasificacion: 'GRAVE', movimiento: 'RESTA', puntosMin: '3.00', puntosMax: '10.00', estado: 1}] AS r
  MATCH (cl:Clasificacion {codigo: r.clasificacion})
  MERGE (c:Categoria {idCategoria: toInteger(r.idCategoria)})
  SET c.nombre = r.nombre,
      c.clasificacion = r.clasificacion,
      c.movimiento = r.movimiento,
      c.puntosMin = toFloat(r.puntosMin),
      c.puntosMax = toFloat(r.puntosMax),
      c.estado = CASE toInteger(r.estado) WHEN 1 THEN 'ACTIVA' ELSE 'INACTIVA' END
  WITH c, cl
  CALL (c, cl) {
    OPTIONAL MATCH (c)-[x:DE_CLASIFICACION]->(otra:Clasificacion)
    WHERE otra <> cl
    DELETE x
  }
  MERGE (c)-[:DE_CLASIFICACION]->(cl)
  WITH count(c) AS aplicadas
  RETURN 5 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 6, grupo: 'carga', caso: 'completa · categorias (5 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · calendario (87 filas, años [2025])

CALL () {
  // [{clave: '1|2025-03-03', idJornada: 1, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-04', idJornada: 1, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-05', idJornada: 1, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado de prueba Matutina', cerrado: 0}, {clave: '1|2025-03-06', idJornada: 1, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-07', idJornada: 1, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-08', idJornada: 1, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-09', idJornada: 1, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-10', idJornada: 1, idPeriodo: 2, fecha: '2025-03-10', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-11', idJornada: 1, idPeriodo: 2, fecha: '2025-03-11', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-12', idJornada: 1, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-13', idJornada: 1, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-14', idJornada: 1, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-15', idJornada: 1, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-16', idJornada: 1, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-17', idJornada: 1, idPeriodo: 3, fecha: '2025-03-17', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-18', idJornada: 1, idPeriodo: 3, fecha: '2025-03-18', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-19', idJornada: 1, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-20', idJornada: 1, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-21', idJornada: 1, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado general de prueba', cerrado: 0}, {clave: '1|2025-03-22', idJornada: 1, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-23', idJornada: 1, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-24', idJornada: 1, idPeriodo: 4, fecha: '2025-03-24', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-25', idJornada: 1, idPeriodo: 4, fecha: '2025-03-25', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-26', idJornada: 1, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-27', idJornada: 1, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-28', idJornada: 1, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-29', idJornada: 1, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-30', idJornada: 1, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-03', idJornada: 2, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-04', idJornada: 2, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-05', idJornada: 2, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-06', idJornada: 2, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-07', idJornada: 2, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-08', idJornada: 2, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-09', idJornada: 2, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-10', idJornada: 2, idPeriodo: 1, fecha: '2025-03-10', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-11', idJornada: 2, idPeriodo: 1, fecha: '2025-03-11', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-12', idJornada: 2, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-13', idJornada: 2, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'SUSPENSION', motivo: 'Suspensión de prueba Vespertina', cerrado: 0}, {clave: '2|2025-03-14', idJornada: 2, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-15', idJornada: 2, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-16', idJornada: 2, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-17', idJornada: 2, idPeriodo: 2, fecha: '2025-03-17', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-18', idJornada: 2, idPeriodo: 2, fecha: '2025-03-18', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-19', idJornada: 2, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-20', idJornada: 2, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-21', idJornada: 2, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado general de prueba', cerrado: 0}, {clave: '2|2025-03-22', idJornada: 2, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-23', idJornada: 2, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-24', idJornada: 2, idPeriodo: 3, fecha: '2025-03-24', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-25', idJornada: 2, idPeriodo: 3, fecha: '2025-03-25', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-26', idJornada: 2, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-27', idJornada: 2, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-28', idJornada: 2, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-29', idJornada: 2, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-30', idJornada: 2, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-31', idJornada: 2, idPeriodo: 4, fecha: '2025-03-31', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2025-03-01', idJornada: 3, idPeriodo: 1, fecha: '2025-03-01', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-02', idJornada: 3, idPeriodo: 1, fecha: '2025-03-02', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-03', idJornada: 3, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-04', idJornada: 3, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-05', idJornada: 3, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-06', idJornada: 3, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-07', idJornada: 3, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-08', idJornada: 3, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-09', idJornada: 3, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-10', idJornada: 3, idPeriodo: 2, fecha: '2025-03-10', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-11', idJornada: 3, idPeriodo: 2, fecha: '2025-03-11', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-12', idJornada: 3, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-13', idJornada: 3, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-14', idJornada: 3, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-15', idJornada: 3, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-16', idJornada: 3, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-17', idJornada: 3, idPeriodo: 3, fecha: '2025-03-17', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-18', idJornada: 3, idPeriodo: 3, fecha: '2025-03-18', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-19', idJornada: 3, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-20', idJornada: 3, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-21', idJornada: 3, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-22', idJornada: 3, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-23', idJornada: 3, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-24', idJornada: 3, idPeriodo: 4, fecha: '2025-03-24', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-25', idJornada: 3, idPeriodo: 4, fecha: '2025-03-25', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-26', idJornada: 3, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-27', idJornada: 3, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-28', idJornada: 3, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-29', idJornada: 3, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-30', idJornada: 3, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}]: todo el calendario de los años en [2025] (no incremental).
  // Los días de esos años que ya no vienen de MySQL se eliminan; si tienen
  // eventos (no debería pasar) se conservan marcados FUERA_DE_CALENDARIO.
  UNWIND [{clave: '1|2025-03-03', idJornada: 1, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-04', idJornada: 1, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-05', idJornada: 1, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado de prueba Matutina', cerrado: 0}, {clave: '1|2025-03-06', idJornada: 1, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-07', idJornada: 1, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-08', idJornada: 1, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-09', idJornada: 1, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-10', idJornada: 1, idPeriodo: 2, fecha: '2025-03-10', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-11', idJornada: 1, idPeriodo: 2, fecha: '2025-03-11', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-12', idJornada: 1, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-13', idJornada: 1, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-14', idJornada: 1, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-15', idJornada: 1, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-16', idJornada: 1, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-17', idJornada: 1, idPeriodo: 3, fecha: '2025-03-17', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-18', idJornada: 1, idPeriodo: 3, fecha: '2025-03-18', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-19', idJornada: 1, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-20', idJornada: 1, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-21', idJornada: 1, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado general de prueba', cerrado: 0}, {clave: '1|2025-03-22', idJornada: 1, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-23', idJornada: 1, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-24', idJornada: 1, idPeriodo: 4, fecha: '2025-03-24', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-25', idJornada: 1, idPeriodo: 4, fecha: '2025-03-25', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-26', idJornada: 1, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-27', idJornada: 1, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-28', idJornada: 1, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-29', idJornada: 1, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-30', idJornada: 1, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-03', idJornada: 2, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-04', idJornada: 2, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-05', idJornada: 2, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-06', idJornada: 2, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-07', idJornada: 2, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-08', idJornada: 2, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-09', idJornada: 2, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-10', idJornada: 2, idPeriodo: 1, fecha: '2025-03-10', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-11', idJornada: 2, idPeriodo: 1, fecha: '2025-03-11', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-12', idJornada: 2, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-13', idJornada: 2, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'SUSPENSION', motivo: 'Suspensión de prueba Vespertina', cerrado: 0}, {clave: '2|2025-03-14', idJornada: 2, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-15', idJornada: 2, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-16', idJornada: 2, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-17', idJornada: 2, idPeriodo: 2, fecha: '2025-03-17', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-18', idJornada: 2, idPeriodo: 2, fecha: '2025-03-18', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-19', idJornada: 2, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-20', idJornada: 2, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-21', idJornada: 2, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado general de prueba', cerrado: 0}, {clave: '2|2025-03-22', idJornada: 2, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-23', idJornada: 2, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-24', idJornada: 2, idPeriodo: 3, fecha: '2025-03-24', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-25', idJornada: 2, idPeriodo: 3, fecha: '2025-03-25', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-26', idJornada: 2, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-27', idJornada: 2, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-28', idJornada: 2, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-29', idJornada: 2, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-30', idJornada: 2, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-31', idJornada: 2, idPeriodo: 4, fecha: '2025-03-31', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2025-03-01', idJornada: 3, idPeriodo: 1, fecha: '2025-03-01', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-02', idJornada: 3, idPeriodo: 1, fecha: '2025-03-02', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-03', idJornada: 3, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-04', idJornada: 3, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-05', idJornada: 3, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-06', idJornada: 3, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-07', idJornada: 3, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-08', idJornada: 3, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-09', idJornada: 3, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-10', idJornada: 3, idPeriodo: 2, fecha: '2025-03-10', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-11', idJornada: 3, idPeriodo: 2, fecha: '2025-03-11', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-12', idJornada: 3, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-13', idJornada: 3, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-14', idJornada: 3, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-15', idJornada: 3, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-16', idJornada: 3, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-17', idJornada: 3, idPeriodo: 3, fecha: '2025-03-17', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-18', idJornada: 3, idPeriodo: 3, fecha: '2025-03-18', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-19', idJornada: 3, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-20', idJornada: 3, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-21', idJornada: 3, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-22', idJornada: 3, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-23', idJornada: 3, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-24', idJornada: 3, idPeriodo: 4, fecha: '2025-03-24', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-25', idJornada: 3, idPeriodo: 4, fecha: '2025-03-25', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-26', idJornada: 3, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-27', idJornada: 3, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-28', idJornada: 3, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-29', idJornada: 3, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-30', idJornada: 3, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}] AS r
  MATCH (j:Jornada {idJornada: toInteger(r.idJornada)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  WITH r, j, b, date(r.fecha) AS f
  MERGE (d:DiaJornada {clave: r.clave})
  SET d.idJornada = j.idJornada,
      d.fecha = f,
      d.anio = f.year,
      d.mes = f.month,
      d.semana = date.truncate('week', f),
      d.diaSemana = f.dayOfWeek,
      d.tipo = r.tipo,
      d.motivo = r.motivo,
      d.lectivo = (r.tipo = 'LECTIVO'),
      d.cerrado = (toInteger(r.cerrado) = 1)
  MERGE (j)-[:TIENE_DIA]->(d)
  FOREACH (_ IN CASE WHEN r.tipo = 'LECTIVO' THEN [1] ELSE [] END | SET d:DiaAcademico)
  FOREACH (_ IN CASE WHEN r.tipo = 'LECTIVO' THEN [] ELSE [1] END | REMOVE d:DiaAcademico)
  WITH d, b
  CALL (d, b) {
    OPTIONAL MATCH (d)-[x:EN_BIMESTRE]->(otro:Bimestre)
    WHERE otro <> b
    DELETE x
  }
  MERGE (d)-[:EN_BIMESTRE]->(b)
  WITH count(d) AS aplicadas
  CALL () {
    WITH [r IN [{clave: '1|2025-03-03', idJornada: 1, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-04', idJornada: 1, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-05', idJornada: 1, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado de prueba Matutina', cerrado: 0}, {clave: '1|2025-03-06', idJornada: 1, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-07', idJornada: 1, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-08', idJornada: 1, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-09', idJornada: 1, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-10', idJornada: 1, idPeriodo: 2, fecha: '2025-03-10', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-11', idJornada: 1, idPeriodo: 2, fecha: '2025-03-11', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-12', idJornada: 1, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-13', idJornada: 1, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-14', idJornada: 1, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-15', idJornada: 1, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-16', idJornada: 1, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-17', idJornada: 1, idPeriodo: 3, fecha: '2025-03-17', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-18', idJornada: 1, idPeriodo: 3, fecha: '2025-03-18', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-19', idJornada: 1, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-20', idJornada: 1, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-21', idJornada: 1, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado general de prueba', cerrado: 0}, {clave: '1|2025-03-22', idJornada: 1, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-23', idJornada: 1, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-24', idJornada: 1, idPeriodo: 4, fecha: '2025-03-24', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-25', idJornada: 1, idPeriodo: 4, fecha: '2025-03-25', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-26', idJornada: 1, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-27', idJornada: 1, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-28', idJornada: 1, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2025-03-29', idJornada: 1, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2025-03-30', idJornada: 1, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-03', idJornada: 2, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-04', idJornada: 2, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-05', idJornada: 2, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-06', idJornada: 2, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-07', idJornada: 2, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-08', idJornada: 2, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-09', idJornada: 2, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-10', idJornada: 2, idPeriodo: 1, fecha: '2025-03-10', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-11', idJornada: 2, idPeriodo: 1, fecha: '2025-03-11', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-12', idJornada: 2, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-13', idJornada: 2, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'SUSPENSION', motivo: 'Suspensión de prueba Vespertina', cerrado: 0}, {clave: '2|2025-03-14', idJornada: 2, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-15', idJornada: 2, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-16', idJornada: 2, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-17', idJornada: 2, idPeriodo: 2, fecha: '2025-03-17', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-18', idJornada: 2, idPeriodo: 2, fecha: '2025-03-18', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-19', idJornada: 2, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-20', idJornada: 2, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-21', idJornada: 2, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'FERIADO', motivo: 'Feriado general de prueba', cerrado: 0}, {clave: '2|2025-03-22', idJornada: 2, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-23', idJornada: 2, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-24', idJornada: 2, idPeriodo: 3, fecha: '2025-03-24', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-25', idJornada: 2, idPeriodo: 3, fecha: '2025-03-25', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-26', idJornada: 2, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-27', idJornada: 2, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-28', idJornada: 2, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2025-03-29', idJornada: 2, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-30', idJornada: 2, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2025-03-31', idJornada: 2, idPeriodo: 4, fecha: '2025-03-31', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2025-03-01', idJornada: 3, idPeriodo: 1, fecha: '2025-03-01', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-02', idJornada: 3, idPeriodo: 1, fecha: '2025-03-02', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-03', idJornada: 3, idPeriodo: 1, fecha: '2025-03-03', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-04', idJornada: 3, idPeriodo: 1, fecha: '2025-03-04', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-05', idJornada: 3, idPeriodo: 1, fecha: '2025-03-05', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-06', idJornada: 3, idPeriodo: 1, fecha: '2025-03-06', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-07', idJornada: 3, idPeriodo: 1, fecha: '2025-03-07', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-08', idJornada: 3, idPeriodo: 1, fecha: '2025-03-08', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-09', idJornada: 3, idPeriodo: 1, fecha: '2025-03-09', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-10', idJornada: 3, idPeriodo: 2, fecha: '2025-03-10', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-11', idJornada: 3, idPeriodo: 2, fecha: '2025-03-11', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-12', idJornada: 3, idPeriodo: 2, fecha: '2025-03-12', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-13', idJornada: 3, idPeriodo: 2, fecha: '2025-03-13', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-14', idJornada: 3, idPeriodo: 2, fecha: '2025-03-14', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-15', idJornada: 3, idPeriodo: 2, fecha: '2025-03-15', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-16', idJornada: 3, idPeriodo: 2, fecha: '2025-03-16', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-17', idJornada: 3, idPeriodo: 3, fecha: '2025-03-17', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-18', idJornada: 3, idPeriodo: 3, fecha: '2025-03-18', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-19', idJornada: 3, idPeriodo: 3, fecha: '2025-03-19', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-20', idJornada: 3, idPeriodo: 3, fecha: '2025-03-20', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-21', idJornada: 3, idPeriodo: 3, fecha: '2025-03-21', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-22', idJornada: 3, idPeriodo: 3, fecha: '2025-03-22', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-23', idJornada: 3, idPeriodo: 3, fecha: '2025-03-23', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-24', idJornada: 3, idPeriodo: 4, fecha: '2025-03-24', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-25', idJornada: 3, idPeriodo: 4, fecha: '2025-03-25', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-26', idJornada: 3, idPeriodo: 4, fecha: '2025-03-26', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-27', idJornada: 3, idPeriodo: 4, fecha: '2025-03-27', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-28', idJornada: 3, idPeriodo: 4, fecha: '2025-03-28', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2025-03-29', idJornada: 3, idPeriodo: 4, fecha: '2025-03-29', anio: 2025, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2025-03-30', idJornada: 3, idPeriodo: 4, fecha: '2025-03-30', anio: 2025, tipo: 'NO_HABIL', motivo: null, cerrado: 0}] | r.clave] AS claves
    MATCH (d:DiaJornada)
    WHERE d.anio IN [2025] AND NOT d.clave IN claves
    WITH d, COUNT { (d)<-[:EN_DIA]-() } AS eventos
    FOREACH (_ IN CASE WHEN eventos = 0 THEN [1] ELSE [] END | DETACH DELETE d)
    FOREACH (_ IN CASE WHEN eventos > 0 THEN [1] ELSE [] END |
             SET d.tipo = 'FUERA_DE_CALENDARIO', d.lectivo = false
             REMOVE d:DiaAcademico)
  }
  RETURN 87 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 7, grupo: 'carga', caso: 'completa · calendario (87 filas, años [2025])',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · calendario (86 filas, años [2026])

CALL () {
  // [{clave: '1|2026-09-07', idJornada: 1, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-08', idJornada: 1, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-09', idJornada: 1, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-10', idJornada: 1, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-11', idJornada: 1, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-12', idJornada: 1, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-13', idJornada: 1, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-14', idJornada: 1, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-15', idJornada: 1, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '1|2026-09-16', idJornada: 1, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-17', idJornada: 1, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-18', idJornada: 1, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-19', idJornada: 1, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-20', idJornada: 1, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-21', idJornada: 1, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-22', idJornada: 1, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-23', idJornada: 1, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-24', idJornada: 1, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-25', idJornada: 1, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-26', idJornada: 1, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-27', idJornada: 1, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-28', idJornada: 1, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-29', idJornada: 1, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-30', idJornada: 1, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-01', idJornada: 1, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-02', idJornada: 1, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-03', idJornada: 1, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-10-04', idJornada: 1, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-07', idJornada: 2, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-08', idJornada: 2, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-09', idJornada: 2, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-10', idJornada: 2, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-11', idJornada: 2, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-12', idJornada: 2, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-13', idJornada: 2, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-14', idJornada: 2, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-15', idJornada: 2, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '2|2026-09-16', idJornada: 2, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-17', idJornada: 2, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-18', idJornada: 2, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-19', idJornada: 2, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-20', idJornada: 2, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-21', idJornada: 2, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-22', idJornada: 2, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-23', idJornada: 2, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-24', idJornada: 2, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-25', idJornada: 2, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-26', idJornada: 2, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-27', idJornada: 2, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-28', idJornada: 2, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-29', idJornada: 2, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-30', idJornada: 2, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-01', idJornada: 2, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-02', idJornada: 2, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-03', idJornada: 2, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-10-04', idJornada: 2, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-05', idJornada: 3, idPeriodo: 5, fecha: '2026-09-05', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-06', idJornada: 3, idPeriodo: 5, fecha: '2026-09-06', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-07', idJornada: 3, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-08', idJornada: 3, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-09', idJornada: 3, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-10', idJornada: 3, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-11', idJornada: 3, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-12', idJornada: 3, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-13', idJornada: 3, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-14', idJornada: 3, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-15', idJornada: 3, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-16', idJornada: 3, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-17', idJornada: 3, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-18', idJornada: 3, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-19', idJornada: 3, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-20', idJornada: 3, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-21', idJornada: 3, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-22', idJornada: 3, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-23', idJornada: 3, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-24', idJornada: 3, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-25', idJornada: 3, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-26', idJornada: 3, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-27', idJornada: 3, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-28', idJornada: 3, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-29', idJornada: 3, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-30', idJornada: 3, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-01', idJornada: 3, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-02', idJornada: 3, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-03', idJornada: 3, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2026-10-04', idJornada: 3, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}]: todo el calendario de los años en [2026] (no incremental).
  // Los días de esos años que ya no vienen de MySQL se eliminan; si tienen
  // eventos (no debería pasar) se conservan marcados FUERA_DE_CALENDARIO.
  UNWIND [{clave: '1|2026-09-07', idJornada: 1, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-08', idJornada: 1, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-09', idJornada: 1, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-10', idJornada: 1, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-11', idJornada: 1, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-12', idJornada: 1, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-13', idJornada: 1, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-14', idJornada: 1, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-15', idJornada: 1, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '1|2026-09-16', idJornada: 1, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-17', idJornada: 1, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-18', idJornada: 1, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-19', idJornada: 1, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-20', idJornada: 1, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-21', idJornada: 1, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-22', idJornada: 1, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-23', idJornada: 1, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-24', idJornada: 1, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-25', idJornada: 1, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-26', idJornada: 1, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-27', idJornada: 1, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-28', idJornada: 1, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-29', idJornada: 1, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-30', idJornada: 1, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-01', idJornada: 1, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-02', idJornada: 1, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-03', idJornada: 1, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-10-04', idJornada: 1, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-07', idJornada: 2, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-08', idJornada: 2, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-09', idJornada: 2, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-10', idJornada: 2, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-11', idJornada: 2, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-12', idJornada: 2, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-13', idJornada: 2, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-14', idJornada: 2, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-15', idJornada: 2, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '2|2026-09-16', idJornada: 2, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-17', idJornada: 2, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-18', idJornada: 2, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-19', idJornada: 2, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-20', idJornada: 2, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-21', idJornada: 2, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-22', idJornada: 2, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-23', idJornada: 2, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-24', idJornada: 2, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-25', idJornada: 2, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-26', idJornada: 2, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-27', idJornada: 2, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-28', idJornada: 2, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-29', idJornada: 2, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-30', idJornada: 2, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-01', idJornada: 2, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-02', idJornada: 2, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-03', idJornada: 2, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-10-04', idJornada: 2, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-05', idJornada: 3, idPeriodo: 5, fecha: '2026-09-05', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-06', idJornada: 3, idPeriodo: 5, fecha: '2026-09-06', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-07', idJornada: 3, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-08', idJornada: 3, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-09', idJornada: 3, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-10', idJornada: 3, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-11', idJornada: 3, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-12', idJornada: 3, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-13', idJornada: 3, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-14', idJornada: 3, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-15', idJornada: 3, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-16', idJornada: 3, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-17', idJornada: 3, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-18', idJornada: 3, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-19', idJornada: 3, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-20', idJornada: 3, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-21', idJornada: 3, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-22', idJornada: 3, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-23', idJornada: 3, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-24', idJornada: 3, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-25', idJornada: 3, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-26', idJornada: 3, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-27', idJornada: 3, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-28', idJornada: 3, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-29', idJornada: 3, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-30', idJornada: 3, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-01', idJornada: 3, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-02', idJornada: 3, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-03', idJornada: 3, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2026-10-04', idJornada: 3, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}] AS r
  MATCH (j:Jornada {idJornada: toInteger(r.idJornada)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  WITH r, j, b, date(r.fecha) AS f
  MERGE (d:DiaJornada {clave: r.clave})
  SET d.idJornada = j.idJornada,
      d.fecha = f,
      d.anio = f.year,
      d.mes = f.month,
      d.semana = date.truncate('week', f),
      d.diaSemana = f.dayOfWeek,
      d.tipo = r.tipo,
      d.motivo = r.motivo,
      d.lectivo = (r.tipo = 'LECTIVO'),
      d.cerrado = (toInteger(r.cerrado) = 1)
  MERGE (j)-[:TIENE_DIA]->(d)
  FOREACH (_ IN CASE WHEN r.tipo = 'LECTIVO' THEN [1] ELSE [] END | SET d:DiaAcademico)
  FOREACH (_ IN CASE WHEN r.tipo = 'LECTIVO' THEN [] ELSE [1] END | REMOVE d:DiaAcademico)
  WITH d, b
  CALL (d, b) {
    OPTIONAL MATCH (d)-[x:EN_BIMESTRE]->(otro:Bimestre)
    WHERE otro <> b
    DELETE x
  }
  MERGE (d)-[:EN_BIMESTRE]->(b)
  WITH count(d) AS aplicadas
  CALL () {
    WITH [r IN [{clave: '1|2026-09-07', idJornada: 1, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-08', idJornada: 1, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-09', idJornada: 1, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-10', idJornada: 1, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-11', idJornada: 1, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-12', idJornada: 1, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-13', idJornada: 1, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-14', idJornada: 1, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-15', idJornada: 1, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '1|2026-09-16', idJornada: 1, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-17', idJornada: 1, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-18', idJornada: 1, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-19', idJornada: 1, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-20', idJornada: 1, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-21', idJornada: 1, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-22', idJornada: 1, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-23', idJornada: 1, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-24', idJornada: 1, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-25', idJornada: 1, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-26', idJornada: 1, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-27', idJornada: 1, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-28', idJornada: 1, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-29', idJornada: 1, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-30', idJornada: 1, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-01', idJornada: 1, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-02', idJornada: 1, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-03', idJornada: 1, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-10-04', idJornada: 1, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-07', idJornada: 2, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-08', idJornada: 2, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-09', idJornada: 2, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-10', idJornada: 2, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-11', idJornada: 2, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-12', idJornada: 2, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-13', idJornada: 2, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-14', idJornada: 2, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-15', idJornada: 2, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '2|2026-09-16', idJornada: 2, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-17', idJornada: 2, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-18', idJornada: 2, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-19', idJornada: 2, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-20', idJornada: 2, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-21', idJornada: 2, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-22', idJornada: 2, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-23', idJornada: 2, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-24', idJornada: 2, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-25', idJornada: 2, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-26', idJornada: 2, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-27', idJornada: 2, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-28', idJornada: 2, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-29', idJornada: 2, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-30', idJornada: 2, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-01', idJornada: 2, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-02', idJornada: 2, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-03', idJornada: 2, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-10-04', idJornada: 2, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-05', idJornada: 3, idPeriodo: 5, fecha: '2026-09-05', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-06', idJornada: 3, idPeriodo: 5, fecha: '2026-09-06', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-07', idJornada: 3, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-08', idJornada: 3, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-09', idJornada: 3, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-10', idJornada: 3, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-11', idJornada: 3, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-12', idJornada: 3, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-13', idJornada: 3, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-14', idJornada: 3, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-15', idJornada: 3, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-16', idJornada: 3, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-17', idJornada: 3, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-18', idJornada: 3, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-19', idJornada: 3, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-20', idJornada: 3, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-21', idJornada: 3, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-22', idJornada: 3, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-23', idJornada: 3, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-24', idJornada: 3, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-25', idJornada: 3, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-26', idJornada: 3, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-27', idJornada: 3, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-28', idJornada: 3, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-29', idJornada: 3, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-30', idJornada: 3, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-01', idJornada: 3, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-02', idJornada: 3, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-03', idJornada: 3, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2026-10-04', idJornada: 3, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}] | r.clave] AS claves
    MATCH (d:DiaJornada)
    WHERE d.anio IN [2026] AND NOT d.clave IN claves
    WITH d, COUNT { (d)<-[:EN_DIA]-() } AS eventos
    FOREACH (_ IN CASE WHEN eventos = 0 THEN [1] ELSE [] END | DETACH DELETE d)
    FOREACH (_ IN CASE WHEN eventos > 0 THEN [1] ELSE [] END |
             SET d.tipo = 'FUERA_DE_CALENDARIO', d.lectivo = false
             REMOVE d:DiaAcademico)
  }
  RETURN 86 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 8, grupo: 'carga', caso: 'completa · calendario (86 filas, años [2026])',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · secciones (7 filas)

CALL () {
  UNWIND [{idGradoSeccion: 1, anio: '2025', idNivel: 2, codigoNivel: 'PRI', numeroGrado: 1, claveGrado: 'PRI-1', nombreGrado: '1ro Primaria', letra: 'A', idJornada: 1, idCarrera: null, nombre: '1ro Primaria, Sección A (2025) · Matutina', fechaCambio: '2026-10-02 01:09:02'}, {idGradoSeccion: 2, anio: '2025', idNivel: 2, codigoNivel: 'PRI', numeroGrado: 1, claveGrado: 'PRI-1', nombreGrado: '1ro Primaria', letra: 'B', idJornada: 1, idCarrera: null, nombre: '1ro Primaria, Sección B (2025) · Matutina', fechaCambio: '2026-10-02 01:09:02'}, {idGradoSeccion: 3, anio: '2025', idNivel: 3, codigoNivel: 'BAS', numeroGrado: 1, claveGrado: 'BAS-1', nombreGrado: '1ro Básico', letra: 'A', idJornada: 2, idCarrera: null, nombre: '1ro Básico, Sección A (2025) · Vespertina', fechaCambio: '2026-10-02 01:09:02'}, {idGradoSeccion: 4, anio: '2025', idNivel: 4, codigoNivel: 'DIV', numeroGrado: 1, claveGrado: 'DIV-1', nombreGrado: '4to Diversificado', letra: 'A', idJornada: 3, idCarrera: 1, nombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', fechaCambio: '2026-10-02 01:09:02'}, {idGradoSeccion: 5, anio: '2026', idNivel: 2, codigoNivel: 'PRI', numeroGrado: 2, claveGrado: 'PRI-2', nombreGrado: '2do Primaria', letra: 'A', idJornada: 1, idCarrera: null, nombre: '2do Primaria, Sección A (2026) · Matutina', fechaCambio: '2026-10-02 01:09:02'}, {idGradoSeccion: 6, anio: '2026', idNivel: 3, codigoNivel: 'BAS', numeroGrado: 2, claveGrado: 'BAS-2', nombreGrado: '2do Básico', letra: 'A', idJornada: 2, idCarrera: null, nombre: '2do Básico, Sección A (2026) · Vespertina', fechaCambio: '2026-10-02 01:09:02'}, {idGradoSeccion: 7, anio: '2026', idNivel: 4, codigoNivel: 'DIV', numeroGrado: 2, claveGrado: 'DIV-2', nombreGrado: '5to Diversificado', letra: 'A', idJornada: 3, idCarrera: 1, nombre: '5to Diversificado - Perito Contador, Sección A (2026) · Sabado', fechaCambio: '2026-10-02 01:09:02'}] AS r
  MATCH (a:Anio {anio: toInteger(r.anio)})
  MATCH (n:NivelAcademico {idNivel: toInteger(r.idNivel)})
  MATCH (j:Jornada {idJornada: toInteger(r.idJornada)})
  OPTIONAL MATCH (c:Carrera {idCarrera: toInteger(r.idCarrera)})
  WITH r, a, n, j, c
  WHERE r.idCarrera IS NULL OR c IS NOT NULL
  MERGE (g:Grado {clave: r.claveGrado})
  SET g.codigoNivel = r.codigoNivel,
      g.numero = toInteger(r.numeroGrado),
      g.nombre = r.nombreGrado
  MERGE (g)-[:DEL_NIVEL]->(n)
  MERGE (s:Seccion {idGradoSeccion: toInteger(r.idGradoSeccion)})
  SET s.anio = toInteger(r.anio),
      s.letra = r.letra,
      s.nombre = r.nombre
  WITH s, g, a, j, c
  // MySQL solo permite cambiar la estructura de una sección sin
  // estudiantes ni docentes; se reemplazan las relaciones de estructura.
  CALL (s) {
    OPTIONAL MATCH (s)-[x:DE_GRADO|EN_JORNADA|DE_CARRERA|DEL_ANIO]->()
    DELETE x
  }
  MERGE (s)-[:DE_GRADO]->(g)
  MERGE (s)-[:EN_JORNADA]->(j)
  MERGE (s)-[:DEL_ANIO]->(a)
  FOREACH (_ IN CASE WHEN c IS NULL THEN [] ELSE [1] END | MERGE (s)-[:DE_CARRERA]->(c))
  WITH count(s) AS aplicadas
  RETURN 7 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 9, grupo: 'carga', caso: 'completa · secciones (7 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · marca_guardar (secciones)

MERGE (s:Sincronizacion {paso: 'secciones'})
SET s.marcaAgua = '2026-10-02 01:09:02',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 7
RETURN s.paso AS paso;

// completa · estudiantes (10 filas)

CALL () {
  UNWIND [{idEstudiante: 1, codigoPersonal: 'E-01', nombre: 'Ana', apellido: 'López', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 2, codigoPersonal: 'E-02', nombre: 'Bruno', apellido: 'Méndez', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 3, codigoPersonal: 'E-03', nombre: 'Carla', apellido: 'Ruiz', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 4, codigoPersonal: 'E-04', nombre: 'Diego', apellido: 'Soto', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 5, codigoPersonal: 'E-05', nombre: 'Elena', apellido: 'Pérez', estado: 2, fechaCambio: '2026-10-02 01:09:03'}, {idEstudiante: 6, codigoPersonal: 'E-06', nombre: 'Fabio', apellido: 'Gómez', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 7, codigoPersonal: 'E-07', nombre: 'Gloria', apellido: 'Ramírez', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 8, codigoPersonal: 'E-08', nombre: 'Hugo', apellido: 'Castro', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 9, codigoPersonal: 'E-09', nombre: 'Iris', apellido: 'Morales', estado: 1, fechaCambio: '2026-10-02 01:09:02'}, {idEstudiante: 10, codigoPersonal: 'E-10', nombre: 'Jorge', apellido: 'Vega', estado: 1, fechaCambio: '2026-10-02 01:09:02'}] AS r
  MERGE (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  SET e.codigoPersonal = r.codigoPersonal,
      e.nombre = r.nombre,
      e.apellido = r.apellido,
      e.nombreCompleto = r.nombre + ' ' + r.apellido,
      e.estado = CASE toInteger(r.estado) WHEN 1 THEN 'ACTIVO' ELSE 'INACTIVO' END
  WITH count(e) AS aplicadas
  RETURN 10 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 10, grupo: 'carga', caso: 'completa · estudiantes (10 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · marca_guardar (estudiantes)

MERGE (s:Sincronizacion {paso: 'estudiantes'})
SET s.marcaAgua = '2026-10-02 01:09:03',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 10
RETURN s.paso AS paso;

// completa · inscripciones (19 filas)

CALL () {
  UNWIND [{idHistorial: 1, idEstudiante: 1, idGradoSeccion: 1, fechaInicio: '2025-03-03', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 2, idEstudiante: 2, idGradoSeccion: 1, fechaInicio: '2025-03-03', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 3, idEstudiante: 3, idGradoSeccion: 1, fechaInicio: '2025-03-03', fechaFin: '2025-03-16', fechaFinEfectiva: '2025-03-16', tipoIngreso: 'INSCRIPCION', tipoSalida: 'TRASLADO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 4, idEstudiante: 4, idGradoSeccion: 2, fechaInicio: '2025-03-03', fechaFin: '2025-03-19', fechaFinEfectiva: '2025-03-19', tipoIngreso: 'INSCRIPCION', tipoSalida: 'RETIRO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 5, idEstudiante: 5, idGradoSeccion: 2, fechaInicio: '2025-03-03', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 6, idEstudiante: 6, idGradoSeccion: 3, fechaInicio: '2025-03-03', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 7, idEstudiante: 7, idGradoSeccion: 3, fechaInicio: '2025-03-03', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 8, idEstudiante: 9, idGradoSeccion: 4, fechaInicio: '2025-03-01', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 9, idEstudiante: 8, idGradoSeccion: 3, fechaInicio: '2025-03-12', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 10, idEstudiante: 3, idGradoSeccion: 2, fechaInicio: '2025-03-17', fechaFin: '2025-12-31', fechaFinEfectiva: '2025-12-31', tipoIngreso: 'TRASLADO', tipoSalida: 'FIN_CICLO', fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 11, idEstudiante: 1, idGradoSeccion: 5, fechaInicio: '2026-09-07', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 12, idEstudiante: 2, idGradoSeccion: 5, fechaInicio: '2026-09-07', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 13, idEstudiante: 3, idGradoSeccion: 5, fechaInicio: '2026-09-07', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 14, idEstudiante: 4, idGradoSeccion: 5, fechaInicio: '2026-09-07', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 15, idEstudiante: 6, idGradoSeccion: 6, fechaInicio: '2026-09-07', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 16, idEstudiante: 7, idGradoSeccion: 6, fechaInicio: '2026-09-07', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 17, idEstudiante: 8, idGradoSeccion: 6, fechaInicio: '2026-09-07', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 18, idEstudiante: 9, idGradoSeccion: 7, fechaInicio: '2026-09-05', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}, {idHistorial: 19, idEstudiante: 10, idGradoSeccion: 5, fechaInicio: '2026-09-16', fechaFin: null, fechaFinEfectiva: '2026-12-31', tipoIngreso: 'INSCRIPCION', tipoSalida: null, fechaCambio: '2026-10-02 01:09:03'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (s:Seccion {idGradoSeccion: toInteger(r.idGradoSeccion)})
  MERGE (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  SET i.fechaInicio = date(r.fechaInicio),
      i.fechaFin = date(r.fechaFin),
      i.fechaFinEfectiva = date(r.fechaFinEfectiva),
      i.tipoIngreso = r.tipoIngreso,
      i.tipoSalida = r.tipoSalida
  MERGE (e)-[:TIENE_INSCRIPCION]->(i)
  MERGE (i)-[:EN_SECCION]->(s)
  WITH count(i) AS aplicadas
  RETURN 19 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 11, grupo: 'carga', caso: 'completa · inscripciones (19 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · marca_guardar (inscripciones)

MERGE (s:Sincronizacion {paso: 'inscripciones'})
SET s.marcaAgua = '2026-10-02 01:09:03',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 19
RETURN s.paso AS paso;

// completa · asistencias (266 filas)

CALL () {
  UNWIND [{idAsistencia: 1, idEstudiante: 9, idHistorial: 8, clave: '9|2025-03-01', claveDia: '3|2025-03-01', fecha: '2025-03-01', hora: '08:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 2, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-03', claveDia: '1|2025-03-03', fecha: '2025-03-03', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 3, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-03', claveDia: '1|2025-03-03', fecha: '2025-03-03', hora: '07:25:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 4, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-03', claveDia: '1|2025-03-03', fecha: '2025-03-03', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 5, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-03', claveDia: '1|2025-03-03', fecha: '2025-03-03', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 6, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-03', claveDia: '1|2025-03-03', fecha: '2025-03-03', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 7, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-03', claveDia: '2|2025-03-03', fecha: '2025-03-03', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 8, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-03', claveDia: '2|2025-03-03', fecha: '2025-03-03', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 9, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-04', claveDia: '1|2025-03-04', fecha: '2025-03-04', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 10, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-04', claveDia: '1|2025-03-04', fecha: '2025-03-04', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 11, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-04', claveDia: '1|2025-03-04', fecha: '2025-03-04', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 12, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-04', claveDia: '1|2025-03-04', fecha: '2025-03-04', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 13, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-04', claveDia: '1|2025-03-04', fecha: '2025-03-04', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 14, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-04', claveDia: '2|2025-03-04', fecha: '2025-03-04', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 15, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-04', claveDia: '2|2025-03-04', fecha: '2025-03-04', hora: '13:20:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 16, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-05', claveDia: '2|2025-03-05', fecha: '2025-03-05', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 17, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-05', claveDia: '2|2025-03-05', fecha: '2025-03-05', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 18, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-06', claveDia: '1|2025-03-06', fecha: '2025-03-06', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 19, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-06', claveDia: '1|2025-03-06', fecha: '2025-03-06', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 20, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-06', claveDia: '1|2025-03-06', fecha: '2025-03-06', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 21, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-06', claveDia: '1|2025-03-06', fecha: '2025-03-06', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 22, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-06', claveDia: '2|2025-03-06', fecha: '2025-03-06', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 23, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-06', claveDia: '1|2025-03-06', fecha: '2025-03-06', hora: '07:20:00', estado: 'TARDE', metodo: 'MANUAL', corregida: 1, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 24, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-06', claveDia: '2|2025-03-06', fecha: '2025-03-06', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 25, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-07', claveDia: '1|2025-03-07', fecha: '2025-03-07', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 26, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-07', claveDia: '1|2025-03-07', fecha: '2025-03-07', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 27, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-07', claveDia: '1|2025-03-07', fecha: '2025-03-07', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 28, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-07', claveDia: '1|2025-03-07', fecha: '2025-03-07', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 29, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-07', claveDia: '1|2025-03-07', fecha: '2025-03-07', hora: '07:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 30, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-07', claveDia: '2|2025-03-07', fecha: '2025-03-07', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 31, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-07', claveDia: '2|2025-03-07', fecha: '2025-03-07', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 32, idEstudiante: 9, idHistorial: 8, clave: '9|2025-03-08', claveDia: '3|2025-03-08', fecha: '2025-03-08', hora: '08:30:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 33, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-10', claveDia: '1|2025-03-10', fecha: '2025-03-10', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 34, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-10', claveDia: '1|2025-03-10', fecha: '2025-03-10', hora: '07:25:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 35, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-10', claveDia: '1|2025-03-10', fecha: '2025-03-10', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 36, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-10', claveDia: '1|2025-03-10', fecha: '2025-03-10', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 37, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-10', claveDia: '1|2025-03-10', fecha: '2025-03-10', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 38, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-10', claveDia: '2|2025-03-10', fecha: '2025-03-10', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 39, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-10', claveDia: '2|2025-03-10', fecha: '2025-03-10', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 40, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-11', claveDia: '1|2025-03-11', fecha: '2025-03-11', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 41, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-11', claveDia: '1|2025-03-11', fecha: '2025-03-11', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 42, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-11', claveDia: '1|2025-03-11', fecha: '2025-03-11', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 43, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-11', claveDia: '1|2025-03-11', fecha: '2025-03-11', hora: '07:40:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 44, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-11', claveDia: '1|2025-03-11', fecha: '2025-03-11', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 45, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-11', claveDia: '2|2025-03-11', fecha: '2025-03-11', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 46, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-11', claveDia: '2|2025-03-11', fecha: '2025-03-11', hora: '13:20:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 47, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-12', claveDia: '1|2025-03-12', fecha: '2025-03-12', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 48, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-12', claveDia: '1|2025-03-12', fecha: '2025-03-12', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 49, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-12', claveDia: '1|2025-03-12', fecha: '2025-03-12', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 50, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-12', claveDia: '1|2025-03-12', fecha: '2025-03-12', hora: '07:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 51, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-12', claveDia: '2|2025-03-12', fecha: '2025-03-12', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 52, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-12', claveDia: '2|2025-03-12', fecha: '2025-03-12', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 53, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-12', claveDia: '2|2025-03-12', fecha: '2025-03-12', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 54, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-12', claveDia: '1|2025-03-12', fecha: '2025-03-12', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 55, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-13', claveDia: '1|2025-03-13', fecha: '2025-03-13', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 56, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-13', claveDia: '1|2025-03-13', fecha: '2025-03-13', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 57, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-13', claveDia: '1|2025-03-13', fecha: '2025-03-13', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 58, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-13', claveDia: '1|2025-03-13', fecha: '2025-03-13', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 59, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-13', claveDia: '1|2025-03-13', fecha: '2025-03-13', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 60, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-14', claveDia: '1|2025-03-14', fecha: '2025-03-14', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 61, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-14', claveDia: '1|2025-03-14', fecha: '2025-03-14', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 62, idEstudiante: 3, idHistorial: 3, clave: '3|2025-03-14', claveDia: '1|2025-03-14', fecha: '2025-03-14', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 63, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-14', claveDia: '1|2025-03-14', fecha: '2025-03-14', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 64, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-14', claveDia: '1|2025-03-14', fecha: '2025-03-14', hora: '07:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 65, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-14', claveDia: '2|2025-03-14', fecha: '2025-03-14', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 66, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-14', claveDia: '2|2025-03-14', fecha: '2025-03-14', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 67, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-14', claveDia: '2|2025-03-14', fecha: '2025-03-14', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 68, idEstudiante: 9, idHistorial: 8, clave: '9|2025-03-15', claveDia: '3|2025-03-15', fecha: '2025-03-15', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 69, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-17', claveDia: '1|2025-03-17', fecha: '2025-03-17', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 70, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-17', claveDia: '1|2025-03-17', fecha: '2025-03-17', hora: '07:25:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 71, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-17', claveDia: '1|2025-03-17', fecha: '2025-03-17', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 72, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-17', claveDia: '1|2025-03-17', fecha: '2025-03-17', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 73, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-17', claveDia: '1|2025-03-17', fecha: '2025-03-17', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 74, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-17', claveDia: '2|2025-03-17', fecha: '2025-03-17', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 75, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-17', claveDia: '2|2025-03-17', fecha: '2025-03-17', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 76, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-17', claveDia: '2|2025-03-17', fecha: '2025-03-17', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 77, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-18', claveDia: '1|2025-03-18', fecha: '2025-03-18', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 78, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-18', claveDia: '1|2025-03-18', fecha: '2025-03-18', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 79, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-18', claveDia: '1|2025-03-18', fecha: '2025-03-18', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 80, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-18', claveDia: '1|2025-03-18', fecha: '2025-03-18', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 81, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-18', claveDia: '2|2025-03-18', fecha: '2025-03-18', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 82, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-18', claveDia: '2|2025-03-18', fecha: '2025-03-18', hora: '13:20:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 83, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-18', claveDia: '1|2025-03-18', fecha: '2025-03-18', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 84, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-18', claveDia: '2|2025-03-18', fecha: '2025-03-18', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 85, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-19', claveDia: '1|2025-03-19', fecha: '2025-03-19', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 86, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-19', claveDia: '1|2025-03-19', fecha: '2025-03-19', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 87, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-19', claveDia: '1|2025-03-19', fecha: '2025-03-19', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 88, idEstudiante: 4, idHistorial: 4, clave: '4|2025-03-19', claveDia: '1|2025-03-19', fecha: '2025-03-19', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 89, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-19', claveDia: '1|2025-03-19', fecha: '2025-03-19', hora: '07:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 90, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-19', claveDia: '2|2025-03-19', fecha: '2025-03-19', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 91, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-19', claveDia: '2|2025-03-19', fecha: '2025-03-19', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 92, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-19', claveDia: '2|2025-03-19', fecha: '2025-03-19', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 93, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-20', claveDia: '1|2025-03-20', fecha: '2025-03-20', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 94, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-20', claveDia: '1|2025-03-20', fecha: '2025-03-20', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 95, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-20', claveDia: '1|2025-03-20', fecha: '2025-03-20', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 96, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-20', claveDia: '1|2025-03-20', fecha: '2025-03-20', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 97, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-20', claveDia: '2|2025-03-20', fecha: '2025-03-20', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 98, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-20', claveDia: '2|2025-03-20', fecha: '2025-03-20', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 99, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-20', claveDia: '2|2025-03-20', fecha: '2025-03-20', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 100, idEstudiante: 9, idHistorial: 8, clave: '9|2025-03-22', claveDia: '3|2025-03-22', fecha: '2025-03-22', hora: '08:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 101, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-24', claveDia: '1|2025-03-24', fecha: '2025-03-24', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 102, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-24', claveDia: '1|2025-03-24', fecha: '2025-03-24', hora: '07:25:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 103, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-24', claveDia: '1|2025-03-24', fecha: '2025-03-24', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 104, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-24', claveDia: '1|2025-03-24', fecha: '2025-03-24', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 105, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-24', claveDia: '2|2025-03-24', fecha: '2025-03-24', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 106, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-24', claveDia: '2|2025-03-24', fecha: '2025-03-24', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 107, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-24', claveDia: '2|2025-03-24', fecha: '2025-03-24', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 108, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-25', claveDia: '1|2025-03-25', fecha: '2025-03-25', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 109, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-25', claveDia: '1|2025-03-25', fecha: '2025-03-25', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 110, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-25', claveDia: '1|2025-03-25', fecha: '2025-03-25', hora: '06:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 111, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-25', claveDia: '2|2025-03-25', fecha: '2025-03-25', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 112, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-25', claveDia: '2|2025-03-25', fecha: '2025-03-25', hora: '13:20:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 113, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-25', claveDia: '2|2025-03-25', fecha: '2025-03-25', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 114, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-25', claveDia: '1|2025-03-25', fecha: '2025-03-25', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 115, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-26', claveDia: '1|2025-03-26', fecha: '2025-03-26', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 116, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-26', claveDia: '1|2025-03-26', fecha: '2025-03-26', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 117, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-26', claveDia: '1|2025-03-26', fecha: '2025-03-26', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 118, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-26', claveDia: '2|2025-03-26', fecha: '2025-03-26', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 119, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-26', claveDia: '2|2025-03-26', fecha: '2025-03-26', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 120, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-26', claveDia: '2|2025-03-26', fecha: '2025-03-26', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 121, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-26', claveDia: '1|2025-03-26', fecha: '2025-03-26', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 122, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-27', claveDia: '1|2025-03-27', fecha: '2025-03-27', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 123, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-27', claveDia: '1|2025-03-27', fecha: '2025-03-27', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 124, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-27', claveDia: '2|2025-03-27', fecha: '2025-03-27', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 125, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-27', claveDia: '2|2025-03-27', fecha: '2025-03-27', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 126, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-27', claveDia: '1|2025-03-27', fecha: '2025-03-27', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 127, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-27', claveDia: '1|2025-03-27', fecha: '2025-03-27', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 129, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-27', claveDia: '2|2025-03-27', fecha: '2025-03-27', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 130, idEstudiante: 1, idHistorial: 1, clave: '1|2025-03-28', claveDia: '1|2025-03-28', fecha: '2025-03-28', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 131, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-28', claveDia: '1|2025-03-28', fecha: '2025-03-28', hora: '07:02:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 132, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-28', claveDia: '1|2025-03-28', fecha: '2025-03-28', hora: '06:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 133, idEstudiante: 5, idHistorial: 5, clave: '5|2025-03-28', claveDia: '1|2025-03-28', fecha: '2025-03-28', hora: '07:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 134, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-28', claveDia: '2|2025-03-28', fecha: '2025-03-28', hora: '12:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 135, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-28', claveDia: '2|2025-03-28', fecha: '2025-03-28', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 136, idEstudiante: 8, idHistorial: 9, clave: '8|2025-03-28', claveDia: '2|2025-03-28', fecha: '2025-03-28', hora: '13:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 137, idEstudiante: 9, idHistorial: 8, clave: '9|2025-03-29', claveDia: '3|2025-03-29', fecha: '2025-03-29', hora: '07:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 138, idEstudiante: 6, idHistorial: 6, clave: '6|2025-03-31', claveDia: '2|2025-03-31', fecha: '2025-03-31', hora: '12:58:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 139, idEstudiante: 9, idHistorial: 18, clave: '9|2026-09-05', claveDia: '3|2026-09-05', fecha: '2026-09-05', hora: '08:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 140, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-07', claveDia: '1|2026-09-07', fecha: '2026-09-07', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 141, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-07', claveDia: '1|2026-09-07', fecha: '2026-09-07', hora: '07:30:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 142, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-07', claveDia: '1|2026-09-07', fecha: '2026-09-07', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 143, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-07', claveDia: '1|2026-09-07', fecha: '2026-09-07', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 144, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-07', claveDia: '2|2026-09-07', fecha: '2026-09-07', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 145, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-07', claveDia: '2|2026-09-07', fecha: '2026-09-07', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 146, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-07', claveDia: '2|2026-09-07', fecha: '2026-09-07', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 147, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-08', claveDia: '1|2026-09-08', fecha: '2026-09-08', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 148, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-08', claveDia: '1|2026-09-08', fecha: '2026-09-08', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 149, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-08', claveDia: '1|2026-09-08', fecha: '2026-09-08', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 150, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-08', claveDia: '1|2026-09-08', fecha: '2026-09-08', hora: '07:12:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 151, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-08', claveDia: '2|2026-09-08', fecha: '2026-09-08', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 152, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-08', claveDia: '2|2026-09-08', fecha: '2026-09-08', hora: '13:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 153, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-08', claveDia: '2|2026-09-08', fecha: '2026-09-08', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 154, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-09', claveDia: '1|2026-09-09', fecha: '2026-09-09', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 155, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-09', claveDia: '1|2026-09-09', fecha: '2026-09-09', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 156, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-09', claveDia: '1|2026-09-09', fecha: '2026-09-09', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 157, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-09', claveDia: '2|2026-09-09', fecha: '2026-09-09', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 158, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-09', claveDia: '2|2026-09-09', fecha: '2026-09-09', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 159, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-09', claveDia: '2|2026-09-09', fecha: '2026-09-09', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 160, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-09', claveDia: '1|2026-09-09', fecha: '2026-09-09', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 161, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-10', claveDia: '1|2026-09-10', fecha: '2026-09-10', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 162, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-10', claveDia: '1|2026-09-10', fecha: '2026-09-10', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 163, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-10', claveDia: '1|2026-09-10', fecha: '2026-09-10', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 164, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-10', claveDia: '1|2026-09-10', fecha: '2026-09-10', hora: '07:12:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 165, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-10', claveDia: '2|2026-09-10', fecha: '2026-09-10', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 166, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-10', claveDia: '2|2026-09-10', fecha: '2026-09-10', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 167, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-10', claveDia: '2|2026-09-10', fecha: '2026-09-10', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 168, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-11', claveDia: '1|2026-09-11', fecha: '2026-09-11', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 169, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-11', claveDia: '1|2026-09-11', fecha: '2026-09-11', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 170, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-11', claveDia: '1|2026-09-11', fecha: '2026-09-11', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 171, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-11', claveDia: '1|2026-09-11', fecha: '2026-09-11', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 172, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-11', claveDia: '2|2026-09-11', fecha: '2026-09-11', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 173, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-11', claveDia: '2|2026-09-11', fecha: '2026-09-11', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 174, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-11', claveDia: '2|2026-09-11', fecha: '2026-09-11', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 175, idEstudiante: 9, idHistorial: 18, clave: '9|2026-09-12', claveDia: '3|2026-09-12', fecha: '2026-09-12', hora: '08:20:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 176, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-14', claveDia: '1|2026-09-14', fecha: '2026-09-14', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 177, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-14', claveDia: '1|2026-09-14', fecha: '2026-09-14', hora: '07:30:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 178, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-14', claveDia: '1|2026-09-14', fecha: '2026-09-14', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 179, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-14', claveDia: '1|2026-09-14', fecha: '2026-09-14', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 180, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-14', claveDia: '2|2026-09-14', fecha: '2026-09-14', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 181, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-14', claveDia: '2|2026-09-14', fecha: '2026-09-14', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 182, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-14', claveDia: '2|2026-09-14', fecha: '2026-09-14', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 183, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-16', claveDia: '1|2026-09-16', fecha: '2026-09-16', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 184, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-16', claveDia: '1|2026-09-16', fecha: '2026-09-16', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 185, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-16', claveDia: '1|2026-09-16', fecha: '2026-09-16', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 186, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-16', claveDia: '1|2026-09-16', fecha: '2026-09-16', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 187, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-16', claveDia: '1|2026-09-16', fecha: '2026-09-16', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 188, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-16', claveDia: '2|2026-09-16', fecha: '2026-09-16', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 189, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-16', claveDia: '2|2026-09-16', fecha: '2026-09-16', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 190, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-16', claveDia: '2|2026-09-16', fecha: '2026-09-16', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 191, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-17', claveDia: '1|2026-09-17', fecha: '2026-09-17', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 192, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-17', claveDia: '1|2026-09-17', fecha: '2026-09-17', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 193, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-17', claveDia: '1|2026-09-17', fecha: '2026-09-17', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 194, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-17', claveDia: '1|2026-09-17', fecha: '2026-09-17', hora: '07:12:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 195, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-17', claveDia: '1|2026-09-17', fecha: '2026-09-17', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 196, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-17', claveDia: '2|2026-09-17', fecha: '2026-09-17', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 197, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-17', claveDia: '2|2026-09-17', fecha: '2026-09-17', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 198, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-17', claveDia: '2|2026-09-17', fecha: '2026-09-17', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 199, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-18', claveDia: '1|2026-09-18', fecha: '2026-09-18', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 200, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-18', claveDia: '1|2026-09-18', fecha: '2026-09-18', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 201, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-18', claveDia: '1|2026-09-18', fecha: '2026-09-18', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 202, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-18', claveDia: '1|2026-09-18', fecha: '2026-09-18', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 203, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-18', claveDia: '1|2026-09-18', fecha: '2026-09-18', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 204, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-18', claveDia: '2|2026-09-18', fecha: '2026-09-18', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 205, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-18', claveDia: '2|2026-09-18', fecha: '2026-09-18', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 206, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-18', claveDia: '2|2026-09-18', fecha: '2026-09-18', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 207, idEstudiante: 9, idHistorial: 18, clave: '9|2026-09-19', claveDia: '3|2026-09-19', fecha: '2026-09-19', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 208, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-21', claveDia: '1|2026-09-21', fecha: '2026-09-21', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 209, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-21', claveDia: '1|2026-09-21', fecha: '2026-09-21', hora: '07:30:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 210, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-21', claveDia: '1|2026-09-21', fecha: '2026-09-21', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 211, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-21', claveDia: '1|2026-09-21', fecha: '2026-09-21', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 212, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-21', claveDia: '1|2026-09-21', fecha: '2026-09-21', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 213, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-21', claveDia: '2|2026-09-21', fecha: '2026-09-21', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 214, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-21', claveDia: '2|2026-09-21', fecha: '2026-09-21', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 215, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-21', claveDia: '2|2026-09-21', fecha: '2026-09-21', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 216, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-22', claveDia: '1|2026-09-22', fecha: '2026-09-22', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 217, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-22', claveDia: '1|2026-09-22', fecha: '2026-09-22', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 218, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-22', claveDia: '1|2026-09-22', fecha: '2026-09-22', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 219, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-22', claveDia: '1|2026-09-22', fecha: '2026-09-22', hora: '07:12:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 220, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-22', claveDia: '1|2026-09-22', fecha: '2026-09-22', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 221, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-22', claveDia: '2|2026-09-22', fecha: '2026-09-22', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 222, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-22', claveDia: '2|2026-09-22', fecha: '2026-09-22', hora: '13:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 223, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-22', claveDia: '2|2026-09-22', fecha: '2026-09-22', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 224, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-23', claveDia: '1|2026-09-23', fecha: '2026-09-23', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 225, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-23', claveDia: '1|2026-09-23', fecha: '2026-09-23', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 226, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-23', claveDia: '1|2026-09-23', fecha: '2026-09-23', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 227, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-23', claveDia: '1|2026-09-23', fecha: '2026-09-23', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 228, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-23', claveDia: '2|2026-09-23', fecha: '2026-09-23', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 229, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-23', claveDia: '2|2026-09-23', fecha: '2026-09-23', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 230, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-23', claveDia: '2|2026-09-23', fecha: '2026-09-23', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 231, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-23', claveDia: '1|2026-09-23', fecha: '2026-09-23', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 232, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-24', claveDia: '1|2026-09-24', fecha: '2026-09-24', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 233, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-24', claveDia: '1|2026-09-24', fecha: '2026-09-24', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 234, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-24', claveDia: '1|2026-09-24', fecha: '2026-09-24', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 235, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-24', claveDia: '1|2026-09-24', fecha: '2026-09-24', hora: '07:12:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 236, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-24', claveDia: '2|2026-09-24', fecha: '2026-09-24', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 237, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-24', claveDia: '2|2026-09-24', fecha: '2026-09-24', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 238, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-24', claveDia: '1|2026-09-24', fecha: '2026-09-24', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 239, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-24', claveDia: '2|2026-09-24', fecha: '2026-09-24', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 240, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-25', claveDia: '1|2026-09-25', fecha: '2026-09-25', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 241, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-25', claveDia: '1|2026-09-25', fecha: '2026-09-25', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 242, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-25', claveDia: '1|2026-09-25', fecha: '2026-09-25', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 243, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-25', claveDia: '1|2026-09-25', fecha: '2026-09-25', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 244, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-25', claveDia: '1|2026-09-25', fecha: '2026-09-25', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 245, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-25', claveDia: '2|2026-09-25', fecha: '2026-09-25', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 246, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-25', claveDia: '2|2026-09-25', fecha: '2026-09-25', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 247, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-25', claveDia: '2|2026-09-25', fecha: '2026-09-25', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 248, idEstudiante: 9, idHistorial: 18, clave: '9|2026-09-26', claveDia: '3|2026-09-26', fecha: '2026-09-26', hora: '08:01:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 249, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-28', claveDia: '1|2026-09-28', fecha: '2026-09-28', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 250, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-28', claveDia: '1|2026-09-28', fecha: '2026-09-28', hora: '07:30:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 251, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-28', claveDia: '1|2026-09-28', fecha: '2026-09-28', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 252, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-28', claveDia: '1|2026-09-28', fecha: '2026-09-28', hora: '06:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 253, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-28', claveDia: '1|2026-09-28', fecha: '2026-09-28', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 254, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-28', claveDia: '2|2026-09-28', fecha: '2026-09-28', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 255, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-28', claveDia: '2|2026-09-28', fecha: '2026-09-28', hora: '12:59:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 256, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-28', claveDia: '2|2026-09-28', fecha: '2026-09-28', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 257, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-29', claveDia: '1|2026-09-29', fecha: '2026-09-29', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 258, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-29', claveDia: '1|2026-09-29', fecha: '2026-09-29', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 259, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-29', claveDia: '1|2026-09-29', fecha: '2026-09-29', hora: '07:05:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 260, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-29', claveDia: '1|2026-09-29', fecha: '2026-09-29', hora: '07:12:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 261, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-29', claveDia: '1|2026-09-29', fecha: '2026-09-29', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 262, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-29', claveDia: '2|2026-09-29', fecha: '2026-09-29', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 263, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-29', claveDia: '2|2026-09-29', fecha: '2026-09-29', hora: '13:15:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 264, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-29', claveDia: '2|2026-09-29', fecha: '2026-09-29', hora: '13:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 265, idEstudiante: 1, idHistorial: 11, clave: '1|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: '06:55:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 266, idEstudiante: 2, idHistorial: 12, clave: '2|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: '07:00:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 267, idEstudiante: 6, idHistorial: 15, clave: '6|2026-09-30', claveDia: '2|2026-09-30', fecha: '2026-09-30', hora: '12:50:00', estado: 'PRESENTE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:03'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  MATCH (d:DiaJornada {clave: r.claveDia})
  MATCH (es:EstadoAsistencia {codigo: r.estado})
  MERGE (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
  SET a.clave = r.clave,
      a.fecha = date(r.fecha),
      a.hora = localtime(r.hora),
      a.estado = r.estado,
      a.metodo = r.metodo,
      a.corregida = (toInteger(r.corregida) = 1),
      a.justificada = coalesce(a.justificada, false)
  MERGE (e)-[:TIENE_ASISTENCIA]->(a)
  MERGE (a)-[:EN_INSCRIPCION]->(i)
  MERGE (a)-[:EN_DIA]->(d)
  WITH a, es
  // Una corrección puede cambiar el estado: se reemplaza la relación.
  CALL (a, es) {
    OPTIONAL MATCH (a)-[x:CON_ESTADO]->(otro:EstadoAsistencia)
    WHERE otro <> es
    DELETE x
  }
  MERGE (a)-[:CON_ESTADO]->(es)
  WITH count(a) AS aplicadas
  RETURN 266 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 12, grupo: 'carga', caso: 'completa · asistencias (266 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · marca_guardar (asistencias)

MERGE (s:Sincronizacion {paso: 'asistencias'})
SET s.marcaAgua = '2026-10-02 01:09:03',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 266
RETURN s.paso AS paso;

// completa · justificaciones (5 filas)

CALL () {
  UNWIND [{idAsistencia: 24, justificada: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 34, justificada: 1, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 83, justificada: 1, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 121, justificada: 0, fechaCambio: '2026-10-02 01:09:03'}, {idAsistencia: 160, justificada: 1, fechaCambio: '2026-10-02 01:09:03'}] AS r
  MATCH (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
  SET a.justificada = (toInteger(r.justificada) = 1)
  WITH count(a) AS aplicadas
  RETURN 5 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 13, grupo: 'carga', caso: 'completa · justificaciones (5 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · marca_guardar (justificaciones)

MERGE (s:Sincronizacion {paso: 'justificaciones'})
SET s.marcaAgua = '2026-10-02 01:09:03',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 5
RETURN s.paso AS paso;

// completa · actitudinal (63 filas)

CALL () {
  UNWIND [{idActitudinal: 1, idEstudiante: 1, idPeriodo: 1, clave: '1|1', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 2, idEstudiante: 2, idPeriodo: 1, clave: '2|1', punteoActual: '9.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 3, idEstudiante: 3, idPeriodo: 1, clave: '3|1', punteoActual: '9.50', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 4, idEstudiante: 4, idPeriodo: 1, clave: '4|1', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 5, idEstudiante: 5, idPeriodo: 1, clave: '5|1', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 6, idEstudiante: 6, idPeriodo: 1, clave: '6|1', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 7, idEstudiante: 7, idPeriodo: 1, clave: '7|1', punteoActual: '7.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 8, idEstudiante: 9, idPeriodo: 1, clave: '9|1', punteoActual: '9.75', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 9, idEstudiante: 8, idPeriodo: 2, clave: '8|2', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 10, idEstudiante: 3, idPeriodo: 3, clave: '3|3', punteoActual: '8.50', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 11, idEstudiante: 2, idPeriodo: 2, clave: '2|2', punteoActual: '9.50', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 12, idEstudiante: 3, idPeriodo: 2, clave: '3|2', punteoActual: '9.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 13, idEstudiante: 2, idPeriodo: 3, clave: '2|3', punteoActual: '7.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 14, idEstudiante: 7, idPeriodo: 3, clave: '7|3', punteoActual: '6.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 15, idEstudiante: 1, idPeriodo: 4, clave: '1|4', punteoActual: '9.25', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 16, idEstudiante: 1, idPeriodo: 2, clave: '1|2', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 17, idEstudiante: 5, idPeriodo: 2, clave: '5|2', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 18, idEstudiante: 4, idPeriodo: 2, clave: '4|2', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 19, idEstudiante: 6, idPeriodo: 2, clave: '6|2', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 20, idEstudiante: 7, idPeriodo: 2, clave: '7|2', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 21, idEstudiante: 9, idPeriodo: 2, clave: '9|2', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 23, idEstudiante: 2, idPeriodo: 4, clave: '2|4', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 24, idEstudiante: 5, idPeriodo: 4, clave: '5|4', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 25, idEstudiante: 3, idPeriodo: 4, clave: '3|4', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 26, idEstudiante: 6, idPeriodo: 4, clave: '6|4', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 27, idEstudiante: 7, idPeriodo: 4, clave: '7|4', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 28, idEstudiante: 8, idPeriodo: 4, clave: '8|4', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 29, idEstudiante: 9, idPeriodo: 4, clave: '9|4', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 30, idEstudiante: 1, idPeriodo: 5, clave: '1|5', punteoActual: '7.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 31, idEstudiante: 2, idPeriodo: 5, clave: '2|5', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 32, idEstudiante: 3, idPeriodo: 5, clave: '3|5', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 33, idEstudiante: 4, idPeriodo: 5, clave: '4|5', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 34, idEstudiante: 6, idPeriodo: 5, clave: '6|5', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 35, idEstudiante: 7, idPeriodo: 5, clave: '7|5', punteoActual: '8.50', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 36, idEstudiante: 8, idPeriodo: 5, clave: '8|5', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 37, idEstudiante: 9, idPeriodo: 5, clave: '9|5', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 38, idEstudiante: 10, idPeriodo: 6, clave: '10|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 39, idEstudiante: 1, idPeriodo: 6, clave: '1|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 40, idEstudiante: 2, idPeriodo: 7, clave: '2|7', punteoActual: '9.50', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 41, idEstudiante: 7, idPeriodo: 7, clave: '7|7', punteoActual: '8.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 42, idEstudiante: 10, idPeriodo: 8, clave: '10|8', punteoActual: '8.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 43, idEstudiante: 2, idPeriodo: 6, clave: '2|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 44, idEstudiante: 3, idPeriodo: 6, clave: '3|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 45, idEstudiante: 4, idPeriodo: 6, clave: '4|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 46, idEstudiante: 1, idPeriodo: 7, clave: '1|7', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 47, idEstudiante: 3, idPeriodo: 7, clave: '3|7', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 48, idEstudiante: 4, idPeriodo: 7, clave: '4|7', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 49, idEstudiante: 10, idPeriodo: 7, clave: '10|7', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 50, idEstudiante: 1, idPeriodo: 8, clave: '1|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 51, idEstudiante: 2, idPeriodo: 8, clave: '2|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 52, idEstudiante: 3, idPeriodo: 8, clave: '3|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 53, idEstudiante: 4, idPeriodo: 8, clave: '4|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 54, idEstudiante: 6, idPeriodo: 6, clave: '6|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 55, idEstudiante: 7, idPeriodo: 6, clave: '7|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 56, idEstudiante: 8, idPeriodo: 6, clave: '8|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 57, idEstudiante: 6, idPeriodo: 7, clave: '6|7', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 58, idEstudiante: 8, idPeriodo: 7, clave: '8|7', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 59, idEstudiante: 6, idPeriodo: 8, clave: '6|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 60, idEstudiante: 7, idPeriodo: 8, clave: '7|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 61, idEstudiante: 8, idPeriodo: 8, clave: '8|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 62, idEstudiante: 9, idPeriodo: 6, clave: '9|6', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 63, idEstudiante: 9, idPeriodo: 7, clave: '9|7', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}, {idActitudinal: 64, idEstudiante: 9, idPeriodo: 8, clave: '9|8', punteoActual: '10.00', fechaCambio: '2026-10-02 01:09:03'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  MERGE (act:Actitudinal {clave: r.clave})
  SET act.idActitudinal = toInteger(r.idActitudinal),
      act.idEstudiante = e.idEstudiante,
      act.idPeriodo = b.idPeriodo,
      act.punteoInicial = 10.0,
      act.punteoActual = toFloat(r.punteoActual)
  MERGE (e)-[:TIENE_ACTITUDINAL]->(act)
  MERGE (act)-[:DEL_BIMESTRE]->(b)
  WITH count(act) AS aplicadas
  RETURN 63 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 14, grupo: 'carga', caso: 'completa · actitudinal (63 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · marca_guardar (actitudinal)

MERGE (s:Sincronizacion {paso: 'actitudinal'})
SET s.marcaAgua = '2026-10-02 01:09:03',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 63
RETURN s.paso AS paso;

// completa · incidencias (27 filas)

CALL () {
  // Incluye pendientes y rechazadas (estado); las métricas usan solo las
  // APROBADAS. Si MySQL aún no creó el punteo del bimestre, se crea aquí
  // con 10 y el paso "actitudinal" lo actualiza después.
  UNWIND [{idSolicitud: 1, idEstudiante: 2, idHistorial: 2, idPeriodo: 1, idCategoria: 4, claveActitudinal: '2|1', claveDia: '1|2025-03-04', fecha: '2025-03-04', puntos: '2.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '8.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 2, idEstudiante: 3, idHistorial: 3, idPeriodo: 1, idCategoria: 3, claveActitudinal: '3|1', claveDia: '1|2025-03-04', fecha: '2025-03-04', puntos: '0.50', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.50', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 3, idEstudiante: 7, idHistorial: 7, idPeriodo: 1, idCategoria: 4, claveActitudinal: '7|1', claveDia: '2|2025-03-05', fecha: '2025-03-05', puntos: '2.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '8.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 4, idEstudiante: 2, idHistorial: 2, idPeriodo: 1, idCategoria: 1, claveActitudinal: '2|1', claveDia: '1|2025-03-06', fecha: '2025-03-06', puntos: '1.00', estado: 'APROBADA', movimiento: 'SUMA', clasificacion: 'RECONOCIMIENTO', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '8.00', punteoNuevo: '9.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 5, idEstudiante: 7, idHistorial: 7, idPeriodo: 1, idCategoria: 4, claveActitudinal: '7|1', claveDia: '2|2025-03-06', fecha: '2025-03-06', puntos: '1.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '8.00', punteoNuevo: '7.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 6, idEstudiante: 9, idHistorial: 8, idPeriodo: 1, idCategoria: 3, claveActitudinal: '9|1', claveDia: '3|2025-03-08', fecha: '2025-03-08', puntos: '0.25', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.75', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 7, idEstudiante: 6, idHistorial: 6, idPeriodo: 1, idCategoria: 3, claveActitudinal: '6|1', claveDia: '2|2025-03-10', fecha: '2025-03-10', puntos: '0.25', estado: 'PENDIENTE', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: null, punteoAnterior: null, punteoNuevo: null, fechaAplicacion: null, fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 8, idEstudiante: 2, idHistorial: 2, idPeriodo: 2, idCategoria: 3, claveActitudinal: '2|2', claveDia: '1|2025-03-11', fecha: '2025-03-11', puntos: '0.50', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.50', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 9, idEstudiante: 3, idHistorial: 3, idPeriodo: 2, idCategoria: 3, claveActitudinal: '3|2', claveDia: '1|2025-03-12', fecha: '2025-03-12', puntos: '1.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 10, idEstudiante: 8, idHistorial: 9, idPeriodo: 2, idCategoria: 3, claveActitudinal: '8|2', claveDia: '2|2025-03-14', fecha: '2025-03-14', puntos: '0.25', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.75', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 11, idEstudiante: 9, idHistorial: 8, idPeriodo: 2, idCategoria: 3, claveActitudinal: '9|2', claveDia: '3|2025-03-15', fecha: '2025-03-15', puntos: '0.50', estado: 'PENDIENTE', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: null, punteoAnterior: null, punteoNuevo: null, fechaAplicacion: null, fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 12, idEstudiante: 8, idHistorial: 9, idPeriodo: 2, idCategoria: 1, claveActitudinal: '8|2', claveDia: '2|2025-03-17', fecha: '2025-03-17', puntos: '0.25', estado: 'APROBADA', movimiento: 'SUMA', clasificacion: 'RECONOCIMIENTO', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '9.75', punteoNuevo: '10.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 13, idEstudiante: 2, idHistorial: 2, idPeriodo: 3, idCategoria: 5, claveActitudinal: '2|3', claveDia: '1|2025-03-18', fecha: '2025-03-18', puntos: '3.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'GRAVE', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '7.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 14, idEstudiante: 3, idHistorial: 10, idPeriodo: 3, idCategoria: 4, claveActitudinal: '3|3', claveDia: '1|2025-03-19', fecha: '2025-03-19', puntos: '1.50', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '8.50', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 15, idEstudiante: 7, idHistorial: 7, idPeriodo: 3, idCategoria: 5, claveActitudinal: '7|3', claveDia: '2|2025-03-20', fecha: '2025-03-20', puntos: '4.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'GRAVE', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '6.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 16, idEstudiante: 9, idHistorial: 8, idPeriodo: 3, idCategoria: 4, claveActitudinal: '9|3', claveDia: '3|2025-03-22', fecha: '2025-03-22', puntos: '1.00', estado: 'RECHAZADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: null, punteoNuevo: null, fechaAplicacion: null, fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 17, idEstudiante: 1, idHistorial: 1, idPeriodo: 4, idCategoria: 3, claveActitudinal: '1|4', claveDia: '1|2025-03-24', fecha: '2025-03-24', puntos: '1.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 18, idEstudiante: 1, idHistorial: 1, idPeriodo: 4, idCategoria: 1, claveActitudinal: '1|4', claveDia: '1|2025-03-25', fecha: '2025-03-25', puntos: '0.50', estado: 'APROBADA', movimiento: 'SUMA', clasificacion: 'RECONOCIMIENTO', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '9.00', punteoNuevo: '9.50', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 19, idEstudiante: 1, idHistorial: 1, idPeriodo: 4, idCategoria: 3, claveActitudinal: '1|4', claveDia: '1|2025-03-29', fecha: '2025-03-29', puntos: '0.25', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '9.50', punteoNuevo: '9.25', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 20, idEstudiante: 1, idHistorial: 11, idPeriodo: 5, idCategoria: 5, claveActitudinal: '1|5', claveDia: '1|2026-09-08', fecha: '2026-09-08', puntos: '3.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'GRAVE', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '7.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 21, idEstudiante: 7, idHistorial: 16, idPeriodo: 5, idCategoria: 4, claveActitudinal: '7|5', claveDia: '2|2026-09-10', fecha: '2026-09-10', puntos: '1.50', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '8.50', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 22, idEstudiante: 1, idHistorial: 11, idPeriodo: 6, idCategoria: 3, claveActitudinal: '1|6', claveDia: '1|2026-09-17', fecha: '2026-09-17', puntos: '1.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 23, idEstudiante: 1, idHistorial: 11, idPeriodo: 6, idCategoria: 1, claveActitudinal: '1|6', claveDia: '1|2026-09-18', fecha: '2026-09-18', puntos: '1.00', estado: 'APROBADA', movimiento: 'SUMA', clasificacion: 'RECONOCIMIENTO', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '9.00', punteoNuevo: '10.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 24, idEstudiante: 2, idHistorial: 12, idPeriodo: 7, idCategoria: 3, claveActitudinal: '2|7', claveDia: '1|2026-09-22', fecha: '2026-09-22', puntos: '0.50', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '9.50', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 25, idEstudiante: 7, idHistorial: 16, idPeriodo: 7, idCategoria: 4, claveActitudinal: '7|7', claveDia: '2|2026-09-24', fecha: '2026-09-24', puntos: '2.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '8.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 26, idEstudiante: 10, idHistorial: 19, idPeriodo: 8, idCategoria: 4, claveActitudinal: '10|8', claveDia: '1|2026-09-29', fecha: '2026-09-29', puntos: '2.00', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MODERADA', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:03', punteoAnterior: '10.00', punteoNuevo: '8.00', fechaAplicacion: '2026-10-02T01:09:03', fechaCambio: '2026-10-02 01:09:03'}, {idSolicitud: 27, idEstudiante: 10, idHistorial: 19, idPeriodo: 8, idCategoria: 3, claveActitudinal: '10|8', claveDia: '1|2026-09-30', fecha: '2026-09-30', puntos: '0.25', estado: 'PENDIENTE', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: null, punteoAnterior: null, punteoNuevo: null, fechaAplicacion: null, fechaCambio: '2026-10-02 01:09:03'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  MATCH (c:Categoria {idCategoria: toInteger(r.idCategoria)})
  MATCH (d:DiaJornada {clave: r.claveDia})
  MERGE (act:Actitudinal {clave: r.claveActitudinal})
    ON CREATE SET act.idEstudiante = e.idEstudiante,
                  act.idPeriodo = b.idPeriodo,
                  act.punteoInicial = 10.0,
                  act.punteoActual = 10.0
  MERGE (e)-[:TIENE_ACTITUDINAL]->(act)
  MERGE (act)-[:DEL_BIMESTRE]->(b)
  MERGE (inc:Incidencia {idSolicitud: toInteger(r.idSolicitud)})
  SET inc.fecha = date(r.fecha),
      inc.puntos = toFloat(r.puntos),
      inc.movimiento = r.movimiento,
      inc.clasificacion = r.clasificacion,
      inc.delta = CASE r.movimiento WHEN 'SUMA' THEN toFloat(r.puntos) ELSE -toFloat(r.puntos) END,
      inc.estado = r.estado,
      inc.fechaSolicitud = localdatetime(r.fechaSolicitud),
      inc.fechaResolucion = localdatetime(r.fechaResolucion),
      inc.fechaAplicacion = localdatetime(r.fechaAplicacion),
      inc.punteoAnterior = toFloat(r.punteoAnterior),
      inc.punteoNuevo = toFloat(r.punteoNuevo)
  MERGE (act)-[:INCLUYE]->(inc)
  MERGE (inc)-[:DE_CATEGORIA]->(c)
  MERGE (inc)-[:EN_INSCRIPCION]->(i)
  MERGE (inc)-[:EN_DIA]->(d)
  WITH count(inc) AS aplicadas
  RETURN 27 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 15, grupo: 'carga', caso: 'completa · incidencias (27 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// completa · marca_guardar (incidencias)

MERGE (s:Sincronizacion {paso: 'incidencias'})
SET s.marcaAgua = '2026-10-02 01:09:03',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 27
RETURN s.paso AS paso;

// completa · reconciliar_secciones

CALL () {
  MATCH (s:Seccion)
  WHERE NOT s.idGradoSeccion IN [1, 2, 5, 4, 7, 3, 6]
  WITH s, EXISTS { (s)<-[:EN_SECCION]-() } AS conHistoria
  FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE s)
  RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
         count(CASE WHEN conHistoria THEN 1 END) AS conservados
}
CREATE (:PruebaResultado {orden: 16, grupo: 'carga', caso: 'completa · reconciliar_secciones (no debe eliminar nada)',
                         ok: eliminados = 0 AND conservados = 0, filas: eliminados, esperadas: null,
                         diferencias: CASE WHEN eliminados = 0 AND conservados = 0 THEN [] ELSE ['eliminó o conservó nodos'] END});

// completa · reconciliar_estudiantes

CALL () {
  MATCH (e:Estudiante)
  WHERE NOT e.idEstudiante IN [1, 2, 3, 4, 6, 7, 8, 9, 10, 5]
  WITH e, EXISTS { (e)-[:TIENE_INSCRIPCION|TIENE_ASISTENCIA|TIENE_ACTITUDINAL]->() } AS conHistoria
  FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE e)
  RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
         count(CASE WHEN conHistoria THEN 1 END) AS conservados
}
CREATE (:PruebaResultado {orden: 17, grupo: 'carga', caso: 'completa · reconciliar_estudiantes (no debe eliminar nada)',
                         ok: eliminados = 0 AND conservados = 0, filas: eliminados, esperadas: null,
                         diferencias: CASE WHEN eliminados = 0 AND conservados = 0 THEN [] ELSE ['eliminó o conservó nodos'] END});

// completa · reconciliar_categorias

CALL () {
  MATCH (c:Categoria)
  WHERE NOT c.idCategoria IN [2, 5, 3, 4, 1]
  WITH c, EXISTS { (c)<-[:DE_CATEGORIA]-() } AS conHistoria
  FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE c)
  RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
         count(CASE WHEN conHistoria THEN 1 END) AS conservados
}
CREATE (:PruebaResultado {orden: 18, grupo: 'carga', caso: 'completa · reconciliar_categorias (no debe eliminar nada)',
                         ok: eliminados = 0 AND conservados = 0, filas: eliminados, esperadas: null,
                         diferencias: CASE WHEN eliminados = 0 AND conservados = 0 THEN [] ELSE ['eliminó o conservó nodos'] END});

// completa · reconciliar_carreras

CALL () {
  MATCH (c:Carrera)
  WHERE NOT c.idCarrera IN [2, 1]
  WITH c, EXISTS { (c)<-[:DE_CARRERA]-() } AS conHistoria
  FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE c)
  RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
         count(CASE WHEN conHistoria THEN 1 END) AS conservados
}
CREATE (:PruebaResultado {orden: 19, grupo: 'carga', caso: 'completa · reconciliar_carreras (no debe eliminar nada)',
                         ok: eliminados = 0 AND conservados = 0, filas: eliminados, esperadas: null,
                         diferencias: CASE WHEN eliminados = 0 AND conservados = 0 THEN [] ELSE ['eliminó o conservó nodos'] END});

// completa · reconciliar_niveles

CALL () {
  MATCH (n:NivelAcademico)
  WHERE NOT n.idNivel IN [3, 4, 1, 2]
  WITH n, EXISTS { (n)<-[:DEL_NIVEL]-(:Grado)<-[:DE_GRADO]-() } AS conHistoria
  FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE n)
  RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
         count(CASE WHEN conHistoria THEN 1 END) AS conservados
}
CREATE (:PruebaResultado {orden: 20, grupo: 'carga', caso: 'completa · reconciliar_niveles (no debe eliminar nada)',
                         ok: eliminados = 0 AND conservados = 0, filas: eliminados, esperadas: null,
                         diferencias: CASE WHEN eliminados = 0 AND conservados = 0 THEN [] ELSE ['eliminó o conservó nodos'] END});

// completa · reconciliar_jornadas

CALL () {
  MATCH (j:Jornada)
  WHERE NOT j.idJornada IN [1, 2, 3, 4]
  WITH j, EXISTS { (j)<-[:EN_JORNADA]-() } OR EXISTS { (j)-[:TIENE_DIA]->()<-[:EN_DIA]-() } AS conHistoria
  CALL (j, conHistoria) {
    WITH j WHERE NOT conHistoria
    OPTIONAL MATCH (j)-[:TIENE_DIA]->(d:DiaJornada)
    DETACH DELETE d
  }
  FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE j)
  RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
         count(CASE WHEN conHistoria THEN 1 END) AS conservados
}
CREATE (:PruebaResultado {orden: 21, grupo: 'carga', caso: 'completa · reconciliar_jornadas (no debe eliminar nada)',
                         ok: eliminados = 0 AND conservados = 0, filas: eliminados, esperadas: null,
                         diferencias: CASE WHEN eliminados = 0 AND conservados = 0 THEN [] ELSE ['eliminó o conservó nodos'] END});

// completa · limpiar_grados

CALL () {
  MATCH (g:Grado)
  WHERE NOT EXISTS { (g)<-[:DE_GRADO]-(:Seccion) }
  DETACH DELETE g
  RETURN count(*) AS eliminados
}
CREATE (:PruebaResultado {orden: 22, grupo: 'carga', caso: 'completa · limpiar_grados (no debe eliminar nada)',
                         ok: eliminados = 0, filas: eliminados, esperadas: null,
                         diferencias: CASE WHEN eliminados = 0 THEN [] ELSE ['eliminó o conservó nodos'] END});

// 3. Cargas: sincronización incremental (después de cambios en MySQL)

// incremental · anios: 2 filas reenviadas sin cambios, no se repiten

// incremental · bimestres: 8 filas reenviadas sin cambios, no se repiten

// incremental · jornadas: 4 filas reenviadas sin cambios, no se repiten

// incremental · niveles: 4 filas reenviadas sin cambios, no se repiten

// incremental · carreras: 2 filas reenviadas sin cambios, no se repiten

// incremental · categorias: 5 filas reenviadas sin cambios, no se repiten

// incremental · calendario [2025]: sin cambios, no se repite

// incremental · calendario (86 filas, años [2026])

CALL () {
  // [{clave: '1|2026-09-07', idJornada: 1, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-08', idJornada: 1, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-09', idJornada: 1, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-10', idJornada: 1, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-11', idJornada: 1, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-12', idJornada: 1, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-13', idJornada: 1, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-14', idJornada: 1, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-15', idJornada: 1, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '1|2026-09-16', idJornada: 1, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-17', idJornada: 1, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-18', idJornada: 1, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-19', idJornada: 1, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-20', idJornada: 1, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-21', idJornada: 1, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-22', idJornada: 1, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-23', idJornada: 1, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-24', idJornada: 1, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-25', idJornada: 1, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-26', idJornada: 1, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-27', idJornada: 1, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-28', idJornada: 1, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-29', idJornada: 1, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-30', idJornada: 1, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-10-01', idJornada: 1, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-02', idJornada: 1, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-03', idJornada: 1, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-10-04', idJornada: 1, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-07', idJornada: 2, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-08', idJornada: 2, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-09', idJornada: 2, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-10', idJornada: 2, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-11', idJornada: 2, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-12', idJornada: 2, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-13', idJornada: 2, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-14', idJornada: 2, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-15', idJornada: 2, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '2|2026-09-16', idJornada: 2, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-17', idJornada: 2, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-18', idJornada: 2, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-19', idJornada: 2, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-20', idJornada: 2, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-21', idJornada: 2, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-22', idJornada: 2, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-23', idJornada: 2, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-24', idJornada: 2, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-25', idJornada: 2, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-26', idJornada: 2, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-27', idJornada: 2, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-28', idJornada: 2, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-29', idJornada: 2, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-30', idJornada: 2, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-01', idJornada: 2, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-02', idJornada: 2, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-03', idJornada: 2, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-10-04', idJornada: 2, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-05', idJornada: 3, idPeriodo: 5, fecha: '2026-09-05', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-06', idJornada: 3, idPeriodo: 5, fecha: '2026-09-06', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-07', idJornada: 3, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-08', idJornada: 3, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-09', idJornada: 3, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-10', idJornada: 3, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-11', idJornada: 3, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-12', idJornada: 3, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-13', idJornada: 3, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-14', idJornada: 3, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-15', idJornada: 3, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-16', idJornada: 3, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-17', idJornada: 3, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-18', idJornada: 3, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-19', idJornada: 3, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-20', idJornada: 3, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-21', idJornada: 3, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-22', idJornada: 3, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-23', idJornada: 3, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-24', idJornada: 3, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-25', idJornada: 3, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-26', idJornada: 3, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-27', idJornada: 3, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-28', idJornada: 3, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-29', idJornada: 3, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-30', idJornada: 3, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-01', idJornada: 3, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-02', idJornada: 3, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-03', idJornada: 3, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2026-10-04', idJornada: 3, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}]: todo el calendario de los años en [2026] (no incremental).
  // Los días de esos años que ya no vienen de MySQL se eliminan; si tienen
  // eventos (no debería pasar) se conservan marcados FUERA_DE_CALENDARIO.
  UNWIND [{clave: '1|2026-09-07', idJornada: 1, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-08', idJornada: 1, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-09', idJornada: 1, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-10', idJornada: 1, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-11', idJornada: 1, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-12', idJornada: 1, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-13', idJornada: 1, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-14', idJornada: 1, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-15', idJornada: 1, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '1|2026-09-16', idJornada: 1, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-17', idJornada: 1, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-18', idJornada: 1, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-19', idJornada: 1, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-20', idJornada: 1, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-21', idJornada: 1, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-22', idJornada: 1, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-23', idJornada: 1, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-24', idJornada: 1, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-25', idJornada: 1, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-26', idJornada: 1, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-27', idJornada: 1, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-28', idJornada: 1, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-29', idJornada: 1, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-30', idJornada: 1, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-10-01', idJornada: 1, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-02', idJornada: 1, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-03', idJornada: 1, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-10-04', idJornada: 1, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-07', idJornada: 2, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-08', idJornada: 2, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-09', idJornada: 2, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-10', idJornada: 2, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-11', idJornada: 2, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-12', idJornada: 2, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-13', idJornada: 2, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-14', idJornada: 2, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-15', idJornada: 2, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '2|2026-09-16', idJornada: 2, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-17', idJornada: 2, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-18', idJornada: 2, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-19', idJornada: 2, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-20', idJornada: 2, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-21', idJornada: 2, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-22', idJornada: 2, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-23', idJornada: 2, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-24', idJornada: 2, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-25', idJornada: 2, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-26', idJornada: 2, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-27', idJornada: 2, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-28', idJornada: 2, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-29', idJornada: 2, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-30', idJornada: 2, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-01', idJornada: 2, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-02', idJornada: 2, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-03', idJornada: 2, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-10-04', idJornada: 2, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-05', idJornada: 3, idPeriodo: 5, fecha: '2026-09-05', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-06', idJornada: 3, idPeriodo: 5, fecha: '2026-09-06', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-07', idJornada: 3, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-08', idJornada: 3, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-09', idJornada: 3, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-10', idJornada: 3, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-11', idJornada: 3, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-12', idJornada: 3, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-13', idJornada: 3, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-14', idJornada: 3, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-15', idJornada: 3, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-16', idJornada: 3, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-17', idJornada: 3, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-18', idJornada: 3, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-19', idJornada: 3, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-20', idJornada: 3, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-21', idJornada: 3, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-22', idJornada: 3, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-23', idJornada: 3, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-24', idJornada: 3, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-25', idJornada: 3, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-26', idJornada: 3, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-27', idJornada: 3, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-28', idJornada: 3, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-29', idJornada: 3, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-30', idJornada: 3, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-01', idJornada: 3, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-02', idJornada: 3, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-03', idJornada: 3, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2026-10-04', idJornada: 3, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}] AS r
  MATCH (j:Jornada {idJornada: toInteger(r.idJornada)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  WITH r, j, b, date(r.fecha) AS f
  MERGE (d:DiaJornada {clave: r.clave})
  SET d.idJornada = j.idJornada,
      d.fecha = f,
      d.anio = f.year,
      d.mes = f.month,
      d.semana = date.truncate('week', f),
      d.diaSemana = f.dayOfWeek,
      d.tipo = r.tipo,
      d.motivo = r.motivo,
      d.lectivo = (r.tipo = 'LECTIVO'),
      d.cerrado = (toInteger(r.cerrado) = 1)
  MERGE (j)-[:TIENE_DIA]->(d)
  FOREACH (_ IN CASE WHEN r.tipo = 'LECTIVO' THEN [1] ELSE [] END | SET d:DiaAcademico)
  FOREACH (_ IN CASE WHEN r.tipo = 'LECTIVO' THEN [] ELSE [1] END | REMOVE d:DiaAcademico)
  WITH d, b
  CALL (d, b) {
    OPTIONAL MATCH (d)-[x:EN_BIMESTRE]->(otro:Bimestre)
    WHERE otro <> b
    DELETE x
  }
  MERGE (d)-[:EN_BIMESTRE]->(b)
  WITH count(d) AS aplicadas
  CALL () {
    WITH [r IN [{clave: '1|2026-09-07', idJornada: 1, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-08', idJornada: 1, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-09', idJornada: 1, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-10', idJornada: 1, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-11', idJornada: 1, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-12', idJornada: 1, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-13', idJornada: 1, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-14', idJornada: 1, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-15', idJornada: 1, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '1|2026-09-16', idJornada: 1, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-17', idJornada: 1, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-18', idJornada: 1, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-19', idJornada: 1, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-20', idJornada: 1, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-21', idJornada: 1, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-22', idJornada: 1, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-23', idJornada: 1, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-24', idJornada: 1, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-25', idJornada: 1, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-26', idJornada: 1, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-27', idJornada: 1, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-09-28', idJornada: 1, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-29', idJornada: 1, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-09-30', idJornada: 1, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '1|2026-10-01', idJornada: 1, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-02', idJornada: 1, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '1|2026-10-03', idJornada: 1, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '1|2026-10-04', idJornada: 1, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-07', idJornada: 2, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-08', idJornada: 2, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-09', idJornada: 2, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-10', idJornada: 2, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-11', idJornada: 2, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-12', idJornada: 2, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-13', idJornada: 2, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-14', idJornada: 2, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-15', idJornada: 2, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'FERIADO', motivo: 'Día de la Independencia', cerrado: 0}, {clave: '2|2026-09-16', idJornada: 2, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-17', idJornada: 2, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-18', idJornada: 2, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-19', idJornada: 2, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-20', idJornada: 2, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-21', idJornada: 2, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-22', idJornada: 2, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-23', idJornada: 2, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-24', idJornada: 2, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-25', idJornada: 2, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-26', idJornada: 2, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-27', idJornada: 2, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-09-28', idJornada: 2, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-29', idJornada: 2, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '2|2026-09-30', idJornada: 2, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-01', idJornada: 2, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-02', idJornada: 2, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '2|2026-10-03', idJornada: 2, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '2|2026-10-04', idJornada: 2, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-05', idJornada: 3, idPeriodo: 5, fecha: '2026-09-05', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-06', idJornada: 3, idPeriodo: 5, fecha: '2026-09-06', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-07', idJornada: 3, idPeriodo: 5, fecha: '2026-09-07', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-08', idJornada: 3, idPeriodo: 5, fecha: '2026-09-08', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-09', idJornada: 3, idPeriodo: 5, fecha: '2026-09-09', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-10', idJornada: 3, idPeriodo: 5, fecha: '2026-09-10', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-11', idJornada: 3, idPeriodo: 5, fecha: '2026-09-11', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-12', idJornada: 3, idPeriodo: 5, fecha: '2026-09-12', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-13', idJornada: 3, idPeriodo: 5, fecha: '2026-09-13', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-14', idJornada: 3, idPeriodo: 6, fecha: '2026-09-14', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-15', idJornada: 3, idPeriodo: 6, fecha: '2026-09-15', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-16', idJornada: 3, idPeriodo: 6, fecha: '2026-09-16', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-17', idJornada: 3, idPeriodo: 6, fecha: '2026-09-17', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-18', idJornada: 3, idPeriodo: 6, fecha: '2026-09-18', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-19', idJornada: 3, idPeriodo: 6, fecha: '2026-09-19', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-20', idJornada: 3, idPeriodo: 6, fecha: '2026-09-20', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-21', idJornada: 3, idPeriodo: 7, fecha: '2026-09-21', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-22', idJornada: 3, idPeriodo: 7, fecha: '2026-09-22', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-23', idJornada: 3, idPeriodo: 7, fecha: '2026-09-23', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-24', idJornada: 3, idPeriodo: 7, fecha: '2026-09-24', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-25', idJornada: 3, idPeriodo: 7, fecha: '2026-09-25', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-26', idJornada: 3, idPeriodo: 7, fecha: '2026-09-26', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 1}, {clave: '3|2026-09-27', idJornada: 3, idPeriodo: 7, fecha: '2026-09-27', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-28', idJornada: 3, idPeriodo: 8, fecha: '2026-09-28', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-29', idJornada: 3, idPeriodo: 8, fecha: '2026-09-29', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-09-30', idJornada: 3, idPeriodo: 8, fecha: '2026-09-30', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-01', idJornada: 3, idPeriodo: 8, fecha: '2026-10-01', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-02', idJornada: 3, idPeriodo: 8, fecha: '2026-10-02', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}, {clave: '3|2026-10-03', idJornada: 3, idPeriodo: 8, fecha: '2026-10-03', anio: 2026, tipo: 'LECTIVO', motivo: null, cerrado: 0}, {clave: '3|2026-10-04', idJornada: 3, idPeriodo: 8, fecha: '2026-10-04', anio: 2026, tipo: 'NO_HABIL', motivo: null, cerrado: 0}] | r.clave] AS claves
    MATCH (d:DiaJornada)
    WHERE d.anio IN [2026] AND NOT d.clave IN claves
    WITH d, COUNT { (d)<-[:EN_DIA]-() } AS eventos
    FOREACH (_ IN CASE WHEN eventos = 0 THEN [1] ELSE [] END | DETACH DELETE d)
    FOREACH (_ IN CASE WHEN eventos > 0 THEN [1] ELSE [] END |
             SET d.tipo = 'FUERA_DE_CALENDARIO', d.lectivo = false
             REMOVE d:DiaAcademico)
  }
  RETURN 86 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 23, grupo: 'carga', caso: 'incremental · calendario (86 filas, años [2026])',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// incremental · calendario [2027]: sin cambios, no se repite

// incremental · secciones: 7 filas reenviadas sin cambios, no se repiten

// incremental · marca_guardar (secciones)

MERGE (s:Sincronizacion {paso: 'secciones'})
SET s.marcaAgua = '2026-10-02 01:09:02',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 7
RETURN s.paso AS paso;

// incremental · estudiantes (1 filas)

CALL () {
  UNWIND [{idEstudiante: 9, codigoPersonal: 'E-09', nombre: 'Iris', apellido: 'Morales Ruiz', estado: 1, fechaCambio: '2026-10-02 01:09:07'}] AS r
  MERGE (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  SET e.codigoPersonal = r.codigoPersonal,
      e.nombre = r.nombre,
      e.apellido = r.apellido,
      e.nombreCompleto = r.nombre + ' ' + r.apellido,
      e.estado = CASE toInteger(r.estado) WHEN 1 THEN 'ACTIVO' ELSE 'INACTIVO' END
  WITH count(e) AS aplicadas
  RETURN 1 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 24, grupo: 'carga', caso: 'incremental · estudiantes (1 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// incremental · marca_guardar (estudiantes)

MERGE (s:Sincronizacion {paso: 'estudiantes'})
SET s.marcaAgua = '2026-10-02 01:09:07',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 2
RETURN s.paso AS paso;

// incremental · inscripciones: 19 filas reenviadas sin cambios, no se repiten

// incremental · marca_guardar (inscripciones)

MERGE (s:Sincronizacion {paso: 'inscripciones'})
SET s.marcaAgua = '2026-10-02 01:09:03',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 19
RETURN s.paso AS paso;

// incremental · asistencias (5 filas)

CALL () {
  UNWIND [{idAsistencia: 197, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-17', claveDia: '2|2026-09-17', fecha: '2026-09-17', hora: '13:20:00', estado: 'TARDE', metodo: 'MANUAL', corregida: 1, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 268, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-30', claveDia: '2|2026-09-30', fecha: '2026-09-30', hora: '13:25:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 269, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 270, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 271, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  MATCH (d:DiaJornada {clave: r.claveDia})
  MATCH (es:EstadoAsistencia {codigo: r.estado})
  MERGE (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
  SET a.clave = r.clave,
      a.fecha = date(r.fecha),
      a.hora = localtime(r.hora),
      a.estado = r.estado,
      a.metodo = r.metodo,
      a.corregida = (toInteger(r.corregida) = 1),
      a.justificada = coalesce(a.justificada, false)
  MERGE (e)-[:TIENE_ASISTENCIA]->(a)
  MERGE (a)-[:EN_INSCRIPCION]->(i)
  MERGE (a)-[:EN_DIA]->(d)
  WITH a, es
  // Una corrección puede cambiar el estado: se reemplaza la relación.
  CALL (a, es) {
    OPTIONAL MATCH (a)-[x:CON_ESTADO]->(otro:EstadoAsistencia)
    WHERE otro <> es
    DELETE x
  }
  MERGE (a)-[:CON_ESTADO]->(es)
  WITH count(a) AS aplicadas
  RETURN 5 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 25, grupo: 'carga', caso: 'incremental · asistencias (5 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// incremental · marca_guardar (asistencias)

MERGE (s:Sincronizacion {paso: 'asistencias'})
SET s.marcaAgua = '2026-10-02 01:09:07',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 270
RETURN s.paso AS paso;

// incremental · justificaciones (1 filas)

CALL () {
  UNWIND [{idAsistencia: 24, justificada: 1, fechaCambio: '2026-10-02 01:09:07'}] AS r
  MATCH (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
  SET a.justificada = (toInteger(r.justificada) = 1)
  WITH count(a) AS aplicadas
  RETURN 1 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 26, grupo: 'carga', caso: 'incremental · justificaciones (1 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// incremental · marca_guardar (justificaciones)

MERGE (s:Sincronizacion {paso: 'justificaciones'})
SET s.marcaAgua = '2026-10-02 01:09:07',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 5
RETURN s.paso AS paso;

// incremental · actitudinal (2 filas)

CALL () {
  UNWIND [{idActitudinal: 42, idEstudiante: 10, idPeriodo: 8, clave: '10|8', punteoActual: '7.75', fechaCambio: '2026-10-02 01:09:07'}, {idActitudinal: 59, idEstudiante: 6, idPeriodo: 8, clave: '6|8', punteoActual: '9.50', fechaCambio: '2026-10-02 01:09:07'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  MERGE (act:Actitudinal {clave: r.clave})
  SET act.idActitudinal = toInteger(r.idActitudinal),
      act.idEstudiante = e.idEstudiante,
      act.idPeriodo = b.idPeriodo,
      act.punteoInicial = 10.0,
      act.punteoActual = toFloat(r.punteoActual)
  MERGE (e)-[:TIENE_ACTITUDINAL]->(act)
  MERGE (act)-[:DEL_BIMESTRE]->(b)
  WITH count(act) AS aplicadas
  RETURN 2 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 27, grupo: 'carga', caso: 'incremental · actitudinal (2 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// incremental · marca_guardar (actitudinal)

MERGE (s:Sincronizacion {paso: 'actitudinal'})
SET s.marcaAgua = '2026-10-02 01:09:07',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 63
RETURN s.paso AS paso;

// incremental · incidencias (2 filas)

CALL () {
  // Incluye pendientes y rechazadas (estado); las métricas usan solo las
  // APROBADAS. Si MySQL aún no creó el punteo del bimestre, se crea aquí
  // con 10 y el paso "actitudinal" lo actualiza después.
  UNWIND [{idSolicitud: 27, idEstudiante: 10, idHistorial: 19, idPeriodo: 8, idCategoria: 3, claveActitudinal: '10|8', claveDia: '1|2026-09-30', fecha: '2026-09-30', puntos: '0.25', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:07', punteoAnterior: '8.00', punteoNuevo: '7.75', fechaAplicacion: '2026-10-02T01:09:07', fechaCambio: '2026-10-02 01:09:07'}, {idSolicitud: 28, idEstudiante: 6, idHistorial: 15, idPeriodo: 8, idCategoria: 3, claveActitudinal: '6|8', claveDia: '2|2026-09-29', fecha: '2026-09-29', puntos: '0.50', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:07', fechaResolucion: '2026-10-02T01:09:07', punteoAnterior: '10.00', punteoNuevo: '9.50', fechaAplicacion: '2026-10-02T01:09:07', fechaCambio: '2026-10-02 01:09:07'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  MATCH (c:Categoria {idCategoria: toInteger(r.idCategoria)})
  MATCH (d:DiaJornada {clave: r.claveDia})
  MERGE (act:Actitudinal {clave: r.claveActitudinal})
    ON CREATE SET act.idEstudiante = e.idEstudiante,
                  act.idPeriodo = b.idPeriodo,
                  act.punteoInicial = 10.0,
                  act.punteoActual = 10.0
  MERGE (e)-[:TIENE_ACTITUDINAL]->(act)
  MERGE (act)-[:DEL_BIMESTRE]->(b)
  MERGE (inc:Incidencia {idSolicitud: toInteger(r.idSolicitud)})
  SET inc.fecha = date(r.fecha),
      inc.puntos = toFloat(r.puntos),
      inc.movimiento = r.movimiento,
      inc.clasificacion = r.clasificacion,
      inc.delta = CASE r.movimiento WHEN 'SUMA' THEN toFloat(r.puntos) ELSE -toFloat(r.puntos) END,
      inc.estado = r.estado,
      inc.fechaSolicitud = localdatetime(r.fechaSolicitud),
      inc.fechaResolucion = localdatetime(r.fechaResolucion),
      inc.fechaAplicacion = localdatetime(r.fechaAplicacion),
      inc.punteoAnterior = toFloat(r.punteoAnterior),
      inc.punteoNuevo = toFloat(r.punteoNuevo)
  MERGE (act)-[:INCLUYE]->(inc)
  MERGE (inc)-[:DE_CATEGORIA]->(c)
  MERGE (inc)-[:EN_INSCRIPCION]->(i)
  MERGE (inc)-[:EN_DIA]->(d)
  WITH count(inc) AS aplicadas
  RETURN 2 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 28, grupo: 'carga', caso: 'incremental · incidencias (2 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// incremental · marca_guardar (incidencias)

MERGE (s:Sincronizacion {paso: 'incidencias'})
SET s.marcaAgua = '2026-10-02 01:09:07',
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = 28
RETURN s.paso AS paso;

// 4. Estructura del grafo

WITH COUNT { (:Anio) } AS total
CREATE (:PruebaResultado {orden: 29, grupo: 'estructura', caso: 'nodos :Anio = 2',
                         ok: total = 2, filas: total, esperadas: 2,
                         diferencias: CASE WHEN total = 2 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Bimestre) } AS total
CREATE (:PruebaResultado {orden: 30, grupo: 'estructura', caso: 'nodos :Bimestre = 8',
                         ok: total = 8, filas: total, esperadas: 8,
                         diferencias: CASE WHEN total = 8 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Jornada) } AS total
CREATE (:PruebaResultado {orden: 31, grupo: 'estructura', caso: 'nodos :Jornada = 4',
                         ok: total = 4, filas: total, esperadas: 4,
                         diferencias: CASE WHEN total = 4 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:DiaJornada) } AS total
CREATE (:PruebaResultado {orden: 32, grupo: 'estructura', caso: 'nodos :DiaJornada = 173',
                         ok: total = 173, filas: total, esperadas: 173,
                         diferencias: CASE WHEN total = 173 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:DiaAcademico) } AS total
CREATE (:PruebaResultado {orden: 33, grupo: 'estructura', caso: 'nodos :DiaAcademico = 85',
                         ok: total = 85, filas: total, esperadas: 85,
                         diferencias: CASE WHEN total = 85 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:NivelAcademico) } AS total
CREATE (:PruebaResultado {orden: 34, grupo: 'estructura', caso: 'nodos :NivelAcademico = 4',
                         ok: total = 4, filas: total, esperadas: 4,
                         diferencias: CASE WHEN total = 4 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Grado) } AS total
CREATE (:PruebaResultado {orden: 35, grupo: 'estructura', caso: 'nodos :Grado = 6',
                         ok: total = 6, filas: total, esperadas: 6,
                         diferencias: CASE WHEN total = 6 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Carrera) } AS total
CREATE (:PruebaResultado {orden: 36, grupo: 'estructura', caso: 'nodos :Carrera = 2',
                         ok: total = 2, filas: total, esperadas: 2,
                         diferencias: CASE WHEN total = 2 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Seccion) } AS total
CREATE (:PruebaResultado {orden: 37, grupo: 'estructura', caso: 'nodos :Seccion = 7',
                         ok: total = 7, filas: total, esperadas: 7,
                         diferencias: CASE WHEN total = 7 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Estudiante) } AS total
CREATE (:PruebaResultado {orden: 38, grupo: 'estructura', caso: 'nodos :Estudiante = 10',
                         ok: total = 10, filas: total, esperadas: 10,
                         diferencias: CASE WHEN total = 10 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Inscripcion) } AS total
CREATE (:PruebaResultado {orden: 39, grupo: 'estructura', caso: 'nodos :Inscripcion = 19',
                         ok: total = 19, filas: total, esperadas: 19,
                         diferencias: CASE WHEN total = 19 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Asistencia) } AS total
CREATE (:PruebaResultado {orden: 40, grupo: 'estructura', caso: 'nodos :Asistencia = 270',
                         ok: total = 270, filas: total, esperadas: 270,
                         diferencias: CASE WHEN total = 270 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Actitudinal) } AS total
CREATE (:PruebaResultado {orden: 41, grupo: 'estructura', caso: 'nodos :Actitudinal = 64',
                         ok: total = 64, filas: total, esperadas: 64,
                         diferencias: CASE WHEN total = 64 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Incidencia) } AS total
CREATE (:PruebaResultado {orden: 42, grupo: 'estructura', caso: 'nodos :Incidencia = 28',
                         ok: total = 28, filas: total, esperadas: 28,
                         diferencias: CASE WHEN total = 28 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Categoria) } AS total
CREATE (:PruebaResultado {orden: 43, grupo: 'estructura', caso: 'nodos :Categoria = 5',
                         ok: total = 5, filas: total, esperadas: 5,
                         diferencias: CASE WHEN total = 5 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:EstadoAsistencia) } AS total
CREATE (:PruebaResultado {orden: 44, grupo: 'estructura', caso: 'nodos :EstadoAsistencia = 3',
                         ok: total = 3, filas: total, esperadas: 3,
                         diferencias: CASE WHEN total = 3 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Clasificacion) } AS total
CREATE (:PruebaResultado {orden: 45, grupo: 'estructura', caso: 'nodos :Clasificacion = 4',
                         ok: total = 4, filas: total, esperadas: 4,
                         diferencias: CASE WHEN total = 4 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Movimiento) } AS total
CREATE (:PruebaResultado {orden: 46, grupo: 'estructura', caso: 'nodos :Movimiento = 2',
                         ok: total = 2, filas: total, esperadas: 2,
                         diferencias: CASE WHEN total = 2 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Sincronizacion) } AS total
CREATE (:PruebaResultado {orden: 47, grupo: 'estructura', caso: 'nodos :Sincronizacion = 7',
                         ok: total = 7, filas: total, esperadas: 7,
                         diferencias: CASE WHEN total = 7 THEN [] ELSE ['hay ' + toString(total)] END});

CALL () {
  MATCH (a:Asistencia) WHERE COUNT { (a)-[:CON_ESTADO]->() } <> 1 OR COUNT { (a)-[:EN_DIA]->() } <> 1 OR COUNT { (a)-[:EN_INSCRIPCION]->() } <> 1 OR COUNT { (a)<-[:TIENE_ASISTENCIA]-() } <> 1
  RETURN count(*) AS n
}
CREATE (:PruebaResultado {orden: 48, grupo: 'estructura', caso: 'cada Asistencia tiene un estado, un día, una inscripción y un estudiante',
                         ok: n = 0, filas: n, esperadas: 0,
                         diferencias: CASE WHEN n = 0 THEN [] ELSE [toString(n) + ' casos incumplen la regla'] END});

CALL () {
  MATCH (a:Asistencia)-[:CON_ESTADO]->(x:EstadoAsistencia) WHERE x.codigo <> a.estado
  RETURN count(*) AS n
}
CREATE (:PruebaResultado {orden: 49, grupo: 'estructura', caso: 'Asistencia.estado coincide con su relación CON_ESTADO',
                         ok: n = 0, filas: n, esperadas: 0,
                         diferencias: CASE WHEN n = 0 THEN [] ELSE [toString(n) + ' casos incumplen la regla'] END});

CALL () {
  MATCH (d:DiaJornada) WHERE COUNT { (d)-[:EN_BIMESTRE]->() } <> 1 OR COUNT { (d)<-[:TIENE_DIA]-() } <> 1
  RETURN count(*) AS n
}
CREATE (:PruebaResultado {orden: 50, grupo: 'estructura', caso: 'cada DiaJornada tiene un bimestre y una jornada',
                         ok: n = 0, filas: n, esperadas: 0,
                         diferencias: CASE WHEN n = 0 THEN [] ELSE [toString(n) + ' casos incumplen la regla'] END});

CALL () {
  MATCH (d:DiaJornada) WHERE (d:DiaAcademico) <> (d.tipo = 'LECTIVO')
  RETURN count(*) AS n
}
CREATE (:PruebaResultado {orden: 51, grupo: 'estructura', caso: 'DiaAcademico solo en días LECTIVO',
                         ok: n = 0, filas: n, esperadas: 0,
                         diferencias: CASE WHEN n = 0 THEN [] ELSE [toString(n) + ' casos incumplen la regla'] END});

CALL () {
  MATCH (i:Incidencia) WHERE NOT EXISTS { MATCH (e:Estudiante)-[:TIENE_ACTITUDINAL]->(act:Actitudinal)-[:INCLUYE]->(i), (i)-[:EN_INSCRIPCION]->(:Inscripcion)<-[:TIENE_INSCRIPCION]-(e), (act)-[:DEL_BIMESTRE]->(:Bimestre)<-[:EN_BIMESTRE]-(:DiaJornada)<-[:EN_DIA]-(i) }
  RETURN count(*) AS n
}
CREATE (:PruebaResultado {orden: 52, grupo: 'estructura', caso: 'cada Incidencia cuelga de un Actitudinal de su estudiante y bimestre',
                         ok: n = 0, filas: n, esperadas: 0,
                         diferencias: CASE WHEN n = 0 THEN [] ELSE [toString(n) + ' casos incumplen la regla'] END});

CALL () {
  MATCH (s:Seccion) WHERE COUNT { (s)-[:DE_GRADO]->() } <> 1 OR COUNT { (s)-[:EN_JORNADA]->() } <> 1 OR COUNT { (s)-[:DEL_ANIO]->() } <> 1
  RETURN count(*) AS n
}
CREATE (:PruebaResultado {orden: 53, grupo: 'estructura', caso: 'cada Seccion tiene grado, jornada y año',
                         ok: n = 0, filas: n, esperadas: 0,
                         diferencias: CASE WHEN n = 0 THEN [] ELSE [toString(n) + ' casos incumplen la regla'] END});

CALL () {
  MATCH (a:Asistencia)-[:EN_INSCRIPCION]->(:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(j:Jornada) WHERE NOT EXISTS { (a)-[:EN_DIA]->(:DiaJornada)<-[:TIENE_DIA]-(j) }
  RETURN count(*) AS n
}
CREATE (:PruebaResultado {orden: 54, grupo: 'estructura', caso: 'la Asistencia está en un día de la jornada de su sección',
                         ok: n = 0, filas: n, esperadas: 0,
                         diferencias: CASE WHEN n = 0 THEN [] ELSE [toString(n) + ' casos incumplen la regla'] END});

WITH COUNT { (:Bimestre)-[:SIGUIENTE]->(:Bimestre) } AS total
CREATE (:PruebaResultado {orden: 55, grupo: 'estructura', caso: 'cadena Bimestre-[:SIGUIENTE] con 7 enlaces',
                         ok: total = 7, filas: total, esperadas: 7,
                         diferencias: CASE WHEN total = 7 THEN [] ELSE ['hay ' + toString(total)] END});

OPTIONAL MATCH (x:Asistencia {clave: '8|2026-09-17'})
WITH x, COUNT { (x)-[:CON_ESTADO]->() } AS n,
     COUNT { (x)-[:CON_ESTADO]->(:EstadoAsistencia {codigo: 'TARDE'}) } AS nEstado
CREATE (:PruebaResultado {orden: 56, grupo: 'incremental', caso: 'corrección: E-08 el 2026-09-17 queda TARDE (CON_ESTADO reemplazada)',
                         ok: coalesce(x.estado = 'TARDE' AND x.corregida AND x.metodo = 'MANUAL' AND n = 1 AND nEstado = 1, false), filas: n, esperadas: null,
                         diferencias: [coalesce(x.estado, 'sin asistencia') + ' / relaciones: ' + toString(n)]});

OPTIONAL MATCH (x:Asistencia {clave: '7|2025-03-06'})
CREATE (:PruebaResultado {orden: 57, grupo: 'incremental', caso: 'justificación aprobada después de la carga completa (E-07, 2025-03-06)',
                         ok: coalesce(x.justificada, false), filas: null, esperadas: null,
                         diferencias: CASE WHEN x.justificada THEN [] ELSE ['no quedó justificada'] END});

OPTIONAL MATCH (:Estudiante {idEstudiante: 10})-[:TIENE_ACTITUDINAL]->(:Actitudinal)-[:INCLUYE]->(i:Incidencia {fecha: date('2026-09-30')})
CREATE (:PruebaResultado {orden: 58, grupo: 'incremental', caso: 'incidencia pendiente que se aprobó (E-10, 2026-09-30)',
                         ok: coalesce(i.estado = 'APROBADA', false), filas: null, esperadas: null,
                         diferencias: [coalesce(i.estado, 'no encontrada')]});

OPTIONAL MATCH (d:DiaJornada {clave: '1|2026-09-30'})
WITH d, COUNT { (d)<-[:EN_DIA]-(:Asistencia) } AS n
CREATE (:PruebaResultado {orden: 59, grupo: 'incremental', caso: 'cierre posterior: Matutina 2026-09-30 cerrada y con 5 registros',
                         ok: coalesce(d.cerrado, false) AND n = 5, filas: n, esperadas: 5,
                         diferencias: []});

OPTIONAL MATCH (e:Estudiante {idEstudiante: 9})
CREATE (:PruebaResultado {orden: 60, grupo: 'incremental', caso: 'cambio de apellido (E-09)',
                         ok: e.nombreCompleto = 'Iris Morales Ruiz', filas: null, esperadas: null,
                         diferencias: [coalesce(e.nombreCompleto, 'no encontrado')]});

// 5. Idempotencia: repetir la última carga de asistencias e incidencias no cambia nada

// repetida · estudiantes (1 filas)

CALL () {
  UNWIND [{idEstudiante: 9, codigoPersonal: 'E-09', nombre: 'Iris', apellido: 'Morales Ruiz', estado: 1, fechaCambio: '2026-10-02 01:09:07'}] AS r
  MERGE (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  SET e.codigoPersonal = r.codigoPersonal,
      e.nombre = r.nombre,
      e.apellido = r.apellido,
      e.nombreCompleto = r.nombre + ' ' + r.apellido,
      e.estado = CASE toInteger(r.estado) WHEN 1 THEN 'ACTIVO' ELSE 'INACTIVO' END
  WITH count(e) AS aplicadas
  RETURN 1 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 61, grupo: 'carga', caso: 'repetida · estudiantes (1 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// repetida · asistencias (5 filas)

CALL () {
  UNWIND [{idAsistencia: 197, idEstudiante: 8, idHistorial: 17, clave: '8|2026-09-17', claveDia: '2|2026-09-17', fecha: '2026-09-17', hora: '13:20:00', estado: 'TARDE', metodo: 'MANUAL', corregida: 1, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 268, idEstudiante: 7, idHistorial: 16, clave: '7|2026-09-30', claveDia: '2|2026-09-30', fecha: '2026-09-30', hora: '13:25:00', estado: 'TARDE', metodo: 'QR', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 269, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 270, idEstudiante: 4, idHistorial: 14, clave: '4|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}, {idAsistencia: 271, idEstudiante: 10, idHistorial: 19, clave: '10|2026-09-30', claveDia: '1|2026-09-30', fecha: '2026-09-30', hora: null, estado: 'AUSENTE', metodo: 'SISTEMA', corregida: 0, fechaCambio: '2026-10-02 01:09:07'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  MATCH (d:DiaJornada {clave: r.claveDia})
  MATCH (es:EstadoAsistencia {codigo: r.estado})
  MERGE (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
  SET a.clave = r.clave,
      a.fecha = date(r.fecha),
      a.hora = localtime(r.hora),
      a.estado = r.estado,
      a.metodo = r.metodo,
      a.corregida = (toInteger(r.corregida) = 1),
      a.justificada = coalesce(a.justificada, false)
  MERGE (e)-[:TIENE_ASISTENCIA]->(a)
  MERGE (a)-[:EN_INSCRIPCION]->(i)
  MERGE (a)-[:EN_DIA]->(d)
  WITH a, es
  // Una corrección puede cambiar el estado: se reemplaza la relación.
  CALL (a, es) {
    OPTIONAL MATCH (a)-[x:CON_ESTADO]->(otro:EstadoAsistencia)
    WHERE otro <> es
    DELETE x
  }
  MERGE (a)-[:CON_ESTADO]->(es)
  WITH count(a) AS aplicadas
  RETURN 5 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 62, grupo: 'carga', caso: 'repetida · asistencias (5 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// repetida · justificaciones (1 filas)

CALL () {
  UNWIND [{idAsistencia: 24, justificada: 1, fechaCambio: '2026-10-02 01:09:07'}] AS r
  MATCH (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
  SET a.justificada = (toInteger(r.justificada) = 1)
  WITH count(a) AS aplicadas
  RETURN 1 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 63, grupo: 'carga', caso: 'repetida · justificaciones (1 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

// repetida · incidencias (2 filas)

CALL () {
  // Incluye pendientes y rechazadas (estado); las métricas usan solo las
  // APROBADAS. Si MySQL aún no creó el punteo del bimestre, se crea aquí
  // con 10 y el paso "actitudinal" lo actualiza después.
  UNWIND [{idSolicitud: 27, idEstudiante: 10, idHistorial: 19, idPeriodo: 8, idCategoria: 3, claveActitudinal: '10|8', claveDia: '1|2026-09-30', fecha: '2026-09-30', puntos: '0.25', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:03', fechaResolucion: '2026-10-02T01:09:07', punteoAnterior: '8.00', punteoNuevo: '7.75', fechaAplicacion: '2026-10-02T01:09:07', fechaCambio: '2026-10-02 01:09:07'}, {idSolicitud: 28, idEstudiante: 6, idHistorial: 15, idPeriodo: 8, idCategoria: 3, claveActitudinal: '6|8', claveDia: '2|2026-09-29', fecha: '2026-09-29', puntos: '0.50', estado: 'APROBADA', movimiento: 'RESTA', clasificacion: 'MENOR', fechaSolicitud: '2026-10-02T01:09:07', fechaResolucion: '2026-10-02T01:09:07', punteoAnterior: '10.00', punteoNuevo: '9.50', fechaAplicacion: '2026-10-02T01:09:07', fechaCambio: '2026-10-02 01:09:07'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
  MATCH (c:Categoria {idCategoria: toInteger(r.idCategoria)})
  MATCH (d:DiaJornada {clave: r.claveDia})
  MERGE (act:Actitudinal {clave: r.claveActitudinal})
    ON CREATE SET act.idEstudiante = e.idEstudiante,
                  act.idPeriodo = b.idPeriodo,
                  act.punteoInicial = 10.0,
                  act.punteoActual = 10.0
  MERGE (e)-[:TIENE_ACTITUDINAL]->(act)
  MERGE (act)-[:DEL_BIMESTRE]->(b)
  MERGE (inc:Incidencia {idSolicitud: toInteger(r.idSolicitud)})
  SET inc.fecha = date(r.fecha),
      inc.puntos = toFloat(r.puntos),
      inc.movimiento = r.movimiento,
      inc.clasificacion = r.clasificacion,
      inc.delta = CASE r.movimiento WHEN 'SUMA' THEN toFloat(r.puntos) ELSE -toFloat(r.puntos) END,
      inc.estado = r.estado,
      inc.fechaSolicitud = localdatetime(r.fechaSolicitud),
      inc.fechaResolucion = localdatetime(r.fechaResolucion),
      inc.fechaAplicacion = localdatetime(r.fechaAplicacion),
      inc.punteoAnterior = toFloat(r.punteoAnterior),
      inc.punteoNuevo = toFloat(r.punteoNuevo)
  MERGE (act)-[:INCLUYE]->(inc)
  MERGE (inc)-[:DE_CATEGORIA]->(c)
  MERGE (inc)-[:EN_INSCRIPCION]->(i)
  MERGE (inc)-[:EN_DIA]->(d)
  WITH count(inc) AS aplicadas
  RETURN 2 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 64, grupo: 'carga', caso: 'repetida · incidencias (2 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

WITH COUNT { (:Asistencia) } AS total
CREATE (:PruebaResultado {orden: 65, grupo: 'estructura', caso: 'después de repetir: nodos :Asistencia = 270',
                         ok: total = 270, filas: total, esperadas: 270,
                         diferencias: CASE WHEN total = 270 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Incidencia) } AS total
CREATE (:PruebaResultado {orden: 66, grupo: 'estructura', caso: 'después de repetir: nodos :Incidencia = 28',
                         ok: total = 28, filas: total, esperadas: 28,
                         diferencias: CASE WHEN total = 28 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Actitudinal) } AS total
CREATE (:PruebaResultado {orden: 67, grupo: 'estructura', caso: 'después de repetir: nodos :Actitudinal = 64',
                         ok: total = 64, filas: total, esperadas: 64,
                         diferencias: CASE WHEN total = 64 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:DiaJornada) } AS total
CREATE (:PruebaResultado {orden: 68, grupo: 'estructura', caso: 'después de repetir: nodos :DiaJornada = 173',
                         ok: total = 173, filas: total, esperadas: 173,
                         diferencias: CASE WHEN total = 173 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Asistencia)-[:CON_ESTADO]->() } AS total
CREATE (:PruebaResultado {orden: 69, grupo: 'estructura', caso: 'después de repetir: una relación CON_ESTADO por asistencia',
                         ok: total = 270, filas: total, esperadas: 270,
                         diferencias: CASE WHEN total = 270 THEN [] ELSE ['hay ' + toString(total)] END});

WITH COUNT { (:Actitudinal)-[:INCLUYE]->(:Incidencia) } AS total
CREATE (:PruebaResultado {orden: 70, grupo: 'estructura', caso: 'después de repetir: una relación INCLUYE por incidencia',
                         ok: total = 28, filas: total, esperadas: 28,
                         diferencias: CASE WHEN total = 28 THEN [] ELSE ['hay ' + toString(total)] END});

// 6. Métricas: consulta real contra valores esperados

// Métricas · asistencia_metricas · 15 casos
//   asistencia_anual_institucion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   asistencia_anual_seccion_bimestre: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "SECCION", "agrupacion": "BIMESTRE"}
//   asistencia_bimestral_estudiante: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 2, "nivel": "ESTUDIANTE"}
//   asistencia_2026_nivel_semana: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "nivel": "NIVEL", "agrupacion": "SEMANA"}
//   asistencia_rango_jornada_mes: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-03-01", "hasta": "2025-03-31", "nivel": "JORNADA", "agrupacion": "MES"}
//   asistencia_anual_carrera: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "CARRERA"}
//   asistencia_grado_dia_matutina: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "GRADO", "agrupacion": "DIA", "idJornada": 1}
//   asistencia_2026_anio_filtro_basico: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "codigoNivel": "BAS", "agrupacion": "ANIO"}
//   asistencia_filtro_grado_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "claveGrado": "PRI-1", "nivel": "SECCION"}
//   asistencia_filtro_estudiante: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "idEstudiante": 3, "nivel": "SECCION", "agrupacion": "BIMESTRE"}
//   asistencia_filtro_carrera: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31", "idCarrera": 1, "nivel": "SECCION"}
//   asistencia_dia_en_curso_excluido: $p = {"hoy": "2026-09-30", "ahora": "09:00:00", "desde": "2026-09-30", "hasta": "2026-09-30", "nivel": "JORNADA"}
//   asistencia_dia_en_curso_incluido: $p = {"hoy": "2026-09-30", "ahora": "09:00:00", "desde": "2026-09-30", "hasta": "2026-09-30", "nivel": "JORNADA", "incluirDiaEnCurso": true}
//   asistencia_mediodia: $p = {"hoy": "2026-09-30", "ahora": "13:00:00", "desde": "2026-09-28", "hasta": "2026-09-30", "nivel": "SECCION", "agrupacion": "DIA"}
//   asistencia_dos_anios_anio: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31", "agrupacion": "ANIO"}

UNWIND [
  {orden: 71, caso: 'asistencia_anual_institucion · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: 'INSTITUCION|TOTAL', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: 'TOTAL', diasAcademicos: 25, estudiantesActivos: 9, registrosEsperados: 139, registrosRealizados: 137, sinRegistro: 2, presentes: 110, tardanzas: 16, ausencias: 11, presentesPorJustificacion: 0, ausenciasAutomaticas: 11, pctAsistencia: 79.14, pctTardanza: 11.51, pctAusencia: 7.91, pctPuntualidad: 87.3, pctCobertura: 98.56, promedioAusenciasPorEstudiante: 1.22, promedioTardanzasPorEstudiante: 1.78}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 72, caso: 'asistencia_anual_seccion_bimestre · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'SECCION', agrupacion: 'BIMESTRE'}, esperadas: [{k: '1|2025-B1', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: '2025-B1', diasAcademicos: 4, estudiantesActivos: 3, registrosEsperados: 12, registrosRealizados: 12, sinRegistro: 0, presentes: 10, tardanzas: 2, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 83.33, pctTardanza: 16.67, pctAusencia: 0.0, pctPuntualidad: 83.33, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.67}, {k: '1|2025-B2', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: '2025-B2', diasAcademicos: 5, estudiantesActivos: 3, registrosEsperados: 15, registrosRealizados: 15, sinRegistro: 0, presentes: 13, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 86.67, pctTardanza: 6.67, pctAusencia: 6.67, pctPuntualidad: 92.86, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.33}, {k: '1|2025-B3', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: '2025-B3', diasAcademicos: 4, estudiantesActivos: 2, registrosEsperados: 8, registrosRealizados: 8, sinRegistro: 0, presentes: 7, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 87.5, pctTardanza: 12.5, pctAusencia: 0.0, pctPuntualidad: 87.5, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.5}, {k: '1|2025-B4', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: '2025-B4', diasAcademicos: 5, estudiantesActivos: 2, registrosEsperados: 10, registrosRealizados: 10, sinRegistro: 0, presentes: 9, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 90.0, pctTardanza: 10.0, pctAusencia: 0.0, pctPuntualidad: 90.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.5}, {k: '2|2025-B1', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: '2025-B1', diasAcademicos: 4, estudiantesActivos: 2, registrosEsperados: 8, registrosRealizados: 8, sinRegistro: 0, presentes: 7, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 87.5, pctTardanza: 12.5, pctAusencia: 0.0, pctPuntualidad: 87.5, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.5}, {k: '2|2025-B2', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: '2025-B2', diasAcademicos: 5, estudiantesActivos: 2, registrosEsperados: 10, registrosRealizados: 10, sinRegistro: 0, presentes: 7, tardanzas: 3, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 70.0, pctTardanza: 30.0, pctAusencia: 0.0, pctPuntualidad: 70.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.5}, {k: '2|2025-B3', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: '2025-B3', diasAcademicos: 4, estudiantesActivos: 3, registrosEsperados: 11, registrosRealizados: 11, sinRegistro: 0, presentes: 9, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 81.82, pctTardanza: 9.09, pctAusencia: 9.09, pctPuntualidad: 90.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.33}, {k: '2|2025-B4', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: '2025-B4', diasAcademicos: 5, estudiantesActivos: 2, registrosEsperados: 10, registrosRealizados: 10, sinRegistro: 0, presentes: 5, tardanzas: 1, ausencias: 4, presentesPorJustificacion: 0, ausenciasAutomaticas: 4, pctAsistencia: 50.0, pctTardanza: 10.0, pctAusencia: 40.0, pctPuntualidad: 83.33, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 2.0, promedioTardanzasPorEstudiante: 0.5}, {k: '3|2025-B1', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', periodo: '2025-B1', diasAcademicos: 7, estudiantesActivos: 2, registrosEsperados: 14, registrosRealizados: 14, sinRegistro: 0, presentes: 11, tardanzas: 2, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 78.57, pctTardanza: 14.29, pctAusencia: 7.14, pctPuntualidad: 84.62, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.5, promedioTardanzasPorEstudiante: 1.0}, {k: '3|2025-B2', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', periodo: '2025-B2', diasAcademicos: 4, estudiantesActivos: 3, registrosEsperados: 12, registrosRealizados: 12, sinRegistro: 0, presentes: 10, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 83.33, pctTardanza: 8.33, pctAusencia: 8.33, pctPuntualidad: 90.91, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.33}, {k: '3|2025-B3', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', periodo: '2025-B3', diasAcademicos: 4, estudiantesActivos: 3, registrosEsperados: 12, registrosRealizados: 12, sinRegistro: 0, presentes: 10, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 83.33, pctTardanza: 8.33, pctAusencia: 8.33, pctPuntualidad: 90.91, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.33}, {k: '3|2025-B4', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', periodo: '2025-B4', diasAcademicos: 4, estudiantesActivos: 3, registrosEsperados: 12, registrosRealizados: 10, sinRegistro: 2, presentes: 9, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 75.0, pctTardanza: 0.0, pctAusencia: 8.33, pctPuntualidad: 100.0, pctCobertura: 83.33, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.0}, {k: '4|2025-B1', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: '2025-B1', diasAcademicos: 2, estudiantesActivos: 1, registrosEsperados: 2, registrosRealizados: 2, sinRegistro: 0, presentes: 1, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 50.0, pctTardanza: 50.0, pctAusencia: 0.0, pctPuntualidad: 50.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '4|2025-B2', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: '2025-B2', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 100.0, pctPuntualidad: null, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '4|2025-B3', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: '2025-B3', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '4|2025-B4', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: '2025-B4', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 73, caso: 'asistencia_bimestral_estudiante · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 2, nivel: 'ESTUDIANTE'}, esperadas: [{k: '1|TOTAL', grupo: '1', grupoNombre: 'Ana López (E-01)', periodo: 'TOTAL', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 5, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '2|TOTAL', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', periodo: 'TOTAL', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '3|TOTAL', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', periodo: 'TOTAL', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 80.0, pctTardanza: 0.0, pctAusencia: 20.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '4|TOTAL', grupo: '4', grupoNombre: 'Diego Soto (E-04)', periodo: 'TOTAL', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '5|TOTAL', grupo: '5', grupoNombre: 'Elena Pérez (E-05)', periodo: 'TOTAL', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 3, tardanzas: 2, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 60.0, pctTardanza: 40.0, pctAusencia: 0.0, pctPuntualidad: 60.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 2.0}, {k: '6|TOTAL', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: 'TOTAL', diasAcademicos: 4, estudiantesActivos: 1, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 4, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|TOTAL', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: 'TOTAL', diasAcademicos: 4, estudiantesActivos: 1, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 75.0, pctTardanza: 25.0, pctAusencia: 0.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '9|TOTAL', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', periodo: 'TOTAL', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 100.0, pctPuntualidad: null, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|TOTAL', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: 'TOTAL', diasAcademicos: 4, estudiantesActivos: 1, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 75.0, pctTardanza: 0.0, pctAusencia: 25.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 74, caso: 'asistencia_2026_nivel_semana · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, nivel: 'NIVEL', agrupacion: 'SEMANA'}, esperadas: [{k: 'PRI|2026-09-07', grupo: 'PRI', grupoNombre: 'Primaria', periodo: '2026-09-07', diasAcademicos: 5, estudiantesActivos: 4, registrosEsperados: 20, registrosRealizados: 20, sinRegistro: 0, presentes: 16, tardanzas: 3, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 80.0, pctTardanza: 15.0, pctAusencia: 5.0, pctPuntualidad: 84.21, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.25, promedioTardanzasPorEstudiante: 0.75}, {k: 'PRI|2026-09-14', grupo: 'PRI', grupoNombre: 'Primaria', periodo: '2026-09-14', diasAcademicos: 4, estudiantesActivos: 5, registrosEsperados: 19, registrosRealizados: 19, sinRegistro: 0, presentes: 17, tardanzas: 2, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 89.47, pctTardanza: 10.53, pctAusencia: 0.0, pctPuntualidad: 89.47, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.4}, {k: 'PRI|2026-09-21', grupo: 'PRI', grupoNombre: 'Primaria', periodo: '2026-09-21', diasAcademicos: 5, estudiantesActivos: 5, registrosEsperados: 25, registrosRealizados: 25, sinRegistro: 0, presentes: 20, tardanzas: 3, ausencias: 2, presentesPorJustificacion: 0, ausenciasAutomaticas: 2, pctAsistencia: 80.0, pctTardanza: 12.0, pctAusencia: 8.0, pctPuntualidad: 86.96, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.4, promedioTardanzasPorEstudiante: 0.6}, {k: 'PRI|2026-09-28', grupo: 'PRI', grupoNombre: 'Primaria', periodo: '2026-09-28', diasAcademicos: 3, estudiantesActivos: 5, registrosEsperados: 15, registrosRealizados: 15, sinRegistro: 0, presentes: 10, tardanzas: 2, ausencias: 3, presentesPorJustificacion: 0, ausenciasAutomaticas: 3, pctAsistencia: 66.67, pctTardanza: 13.33, pctAusencia: 20.0, pctPuntualidad: 83.33, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.6, promedioTardanzasPorEstudiante: 0.4}, {k: 'BAS|2026-09-07', grupo: 'BAS', grupoNombre: 'Básico', periodo: '2026-09-07', diasAcademicos: 5, estudiantesActivos: 3, registrosEsperados: 15, registrosRealizados: 15, sinRegistro: 0, presentes: 13, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 86.67, pctTardanza: 6.67, pctAusencia: 6.67, pctPuntualidad: 92.86, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.33}, {k: 'BAS|2026-09-14', grupo: 'BAS', grupoNombre: 'Básico', periodo: '2026-09-14', diasAcademicos: 4, estudiantesActivos: 3, registrosEsperados: 12, registrosRealizados: 12, sinRegistro: 0, presentes: 10, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 83.33, pctTardanza: 8.33, pctAusencia: 8.33, pctPuntualidad: 90.91, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.33}, {k: 'BAS|2026-09-21', grupo: 'BAS', grupoNombre: 'Básico', periodo: '2026-09-21', diasAcademicos: 5, estudiantesActivos: 3, registrosEsperados: 15, registrosRealizados: 15, sinRegistro: 0, presentes: 13, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 86.67, pctTardanza: 6.67, pctAusencia: 6.67, pctPuntualidad: 92.86, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 0.33}, {k: 'BAS|2026-09-28', grupo: 'BAS', grupoNombre: 'Básico', periodo: '2026-09-28', diasAcademicos: 3, estudiantesActivos: 3, registrosEsperados: 9, registrosRealizados: 8, sinRegistro: 1, presentes: 6, tardanzas: 2, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 66.67, pctTardanza: 22.22, pctAusencia: 0.0, pctPuntualidad: 75.0, pctCobertura: 88.89, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.67}, {k: 'DIV|2026-08-31', grupo: 'DIV', grupoNombre: 'Diversificado', periodo: '2026-08-31', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: 'DIV|2026-09-07', grupo: 'DIV', grupoNombre: 'Diversificado', periodo: '2026-09-07', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 0.0, pctTardanza: 100.0, pctAusencia: 0.0, pctPuntualidad: 0.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: 'DIV|2026-09-14', grupo: 'DIV', grupoNombre: 'Diversificado', periodo: '2026-09-14', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 100.0, pctPuntualidad: null, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: 'DIV|2026-09-21', grupo: 'DIV', grupoNombre: 'Diversificado', periodo: '2026-09-21', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 75, caso: 'asistencia_rango_jornada_mes · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-03-01', hasta: '2025-03-31', nivel: 'JORNADA', agrupacion: 'MES'}, esperadas: [{k: '1|2025-03', grupo: '1', grupoNombre: 'Matutina', periodo: '2025-03', diasAcademicos: 18, estudiantesActivos: 5, registrosEsperados: 84, registrosRealizados: 84, sinRegistro: 0, presentes: 67, tardanzas: 11, ausencias: 6, presentesPorJustificacion: 0, ausenciasAutomaticas: 6, pctAsistencia: 79.76, pctTardanza: 13.1, pctAusencia: 7.14, pctPuntualidad: 85.9, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.2, promedioTardanzasPorEstudiante: 2.2}, {k: '2|2025-03', grupo: '2', grupoNombre: 'Vespertina', periodo: '2025-03', diasAcademicos: 19, estudiantesActivos: 3, registrosEsperados: 50, registrosRealizados: 48, sinRegistro: 2, presentes: 40, tardanzas: 4, ausencias: 4, presentesPorJustificacion: 0, ausenciasAutomaticas: 4, pctAsistencia: 80.0, pctTardanza: 8.0, pctAusencia: 8.0, pctPuntualidad: 90.91, pctCobertura: 96.0, promedioAusenciasPorEstudiante: 1.33, promedioTardanzasPorEstudiante: 1.33}, {k: '3|2025-03', grupo: '3', grupoNombre: 'Sabado', periodo: '2025-03', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 60.0, pctTardanza: 20.0, pctAusencia: 20.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 76, caso: 'asistencia_anual_carrera · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'CARRERA'}, esperadas: [{k: 'SIN_CARRERA|TOTAL', grupo: 'SIN_CARRERA', grupoNombre: 'Sin carrera', periodo: 'TOTAL', diasAcademicos: 20, estudiantesActivos: 8, registrosEsperados: 134, registrosRealizados: 132, sinRegistro: 2, presentes: 107, tardanzas: 15, ausencias: 10, presentesPorJustificacion: 0, ausenciasAutomaticas: 10, pctAsistencia: 79.85, pctTardanza: 11.19, pctAusencia: 7.46, pctPuntualidad: 87.7, pctCobertura: 98.51, promedioAusenciasPorEstudiante: 1.25, promedioTardanzasPorEstudiante: 1.88}, {k: '1|TOTAL', grupo: '1', grupoNombre: 'Perito Contador', periodo: 'TOTAL', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 60.0, pctTardanza: 20.0, pctAusencia: 20.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 77, caso: 'asistencia_grado_dia_matutina · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'GRADO', agrupacion: 'DIA', idJornada: 1}, esperadas: [{k: 'PRI-1|2025-03-03', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-03', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-04', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-04', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 5, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: 'PRI-1|2025-03-06', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-06', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-07', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-07', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-10', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-10', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-11', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-11', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-12', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-12', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 60.0, pctTardanza: 20.0, pctAusencia: 20.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.2, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-13', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-13', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 5, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: 'PRI-1|2025-03-14', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-14', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-17', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-17', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-18', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-18', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 80.0, pctTardanza: 0.0, pctAusencia: 20.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.2, promedioTardanzasPorEstudiante: 0.0}, {k: 'PRI-1|2025-03-19', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-19', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: 'PRI-1|2025-03-20', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-20', diasAcademicos: 1, estudiantesActivos: 4, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 4, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: 'PRI-1|2025-03-24', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-24', diasAcademicos: 1, estudiantesActivos: 4, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 75.0, pctTardanza: 25.0, pctAusencia: 0.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.25}, {k: 'PRI-1|2025-03-25', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-25', diasAcademicos: 1, estudiantesActivos: 4, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 75.0, pctTardanza: 0.0, pctAusencia: 25.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.25, promedioTardanzasPorEstudiante: 0.0}, {k: 'PRI-1|2025-03-26', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-26', diasAcademicos: 1, estudiantesActivos: 4, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 75.0, pctTardanza: 0.0, pctAusencia: 25.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.25, promedioTardanzasPorEstudiante: 0.0}, {k: 'PRI-1|2025-03-27', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-27', diasAcademicos: 1, estudiantesActivos: 4, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 2, tardanzas: 0, ausencias: 2, presentesPorJustificacion: 0, ausenciasAutomaticas: 2, pctAsistencia: 50.0, pctTardanza: 0.0, pctAusencia: 50.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.5, promedioTardanzasPorEstudiante: 0.0}, {k: 'PRI-1|2025-03-28', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-28', diasAcademicos: 1, estudiantesActivos: 4, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 75.0, pctTardanza: 25.0, pctAusencia: 0.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.25}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 78, caso: 'asistencia_2026_anio_filtro_basico · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, codigoNivel: 'BAS', agrupacion: 'ANIO'}, esperadas: [{k: 'INSTITUCION|2026', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2026', diasAcademicos: 17, estudiantesActivos: 3, registrosEsperados: 51, registrosRealizados: 50, sinRegistro: 1, presentes: 42, tardanzas: 5, ausencias: 3, presentesPorJustificacion: 0, ausenciasAutomaticas: 3, pctAsistencia: 82.35, pctTardanza: 9.8, pctAusencia: 5.88, pctPuntualidad: 89.36, pctCobertura: 98.04, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.67}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 79, caso: 'asistencia_filtro_grado_seccion · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, claveGrado: 'PRI-1', nivel: 'SECCION'}, esperadas: [{k: '1|TOTAL', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: 'TOTAL', diasAcademicos: 18, estudiantesActivos: 3, registrosEsperados: 45, registrosRealizados: 45, sinRegistro: 0, presentes: 39, tardanzas: 5, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 86.67, pctTardanza: 11.11, pctAusencia: 2.22, pctPuntualidad: 88.64, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 1.67}, {k: '2|TOTAL', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: 'TOTAL', diasAcademicos: 18, estudiantesActivos: 3, registrosEsperados: 39, registrosRealizados: 39, sinRegistro: 0, presentes: 28, tardanzas: 6, ausencias: 5, presentesPorJustificacion: 0, ausenciasAutomaticas: 5, pctAsistencia: 71.79, pctTardanza: 15.38, pctAusencia: 12.82, pctPuntualidad: 82.35, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.67, promedioTardanzasPorEstudiante: 2.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 80, caso: 'asistencia_filtro_estudiante · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, idEstudiante: 3, nivel: 'SECCION', agrupacion: 'BIMESTRE'}, esperadas: [{k: '1|2025-B1', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: '2025-B1', diasAcademicos: 4, estudiantesActivos: 1, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 75.0, pctTardanza: 25.0, pctAusencia: 0.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '1|2025-B2', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: '2025-B2', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 80.0, pctTardanza: 0.0, pctAusencia: 20.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '2|2025-B3', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: '2025-B3', diasAcademicos: 4, estudiantesActivos: 1, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 3, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 75.0, pctTardanza: 0.0, pctAusencia: 25.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '2|2025-B4', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: '2025-B4', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 3, tardanzas: 0, ausencias: 2, presentesPorJustificacion: 0, ausenciasAutomaticas: 2, pctAsistencia: 60.0, pctTardanza: 0.0, pctAusencia: 40.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 2.0, promedioTardanzasPorEstudiante: 0.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 81, caso: 'asistencia_filtro_carrera · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', idCarrera: 1, nivel: 'SECCION'}, esperadas: [{k: '4|TOTAL', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: 'TOTAL', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 60.0, pctTardanza: 20.0, pctAusencia: 20.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.0}, {k: '7|TOTAL', grupo: '7', grupoNombre: '5to Diversificado - Perito Contador, Sección A (2026) · Sabado', periodo: 'TOTAL', diasAcademicos: 4, estudiantesActivos: 1, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 2, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 50.0, pctTardanza: 25.0, pctAusencia: 25.0, pctPuntualidad: 66.67, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 82, caso: 'asistencia_dia_en_curso_excluido · asistencia_metricas', p: {hoy: '2026-09-30', ahora: '09:00:00', desde: '2026-09-30', hasta: '2026-09-30', nivel: 'JORNADA'}, esperadas: [], exactas: [], aprox: [], aprox4: [], conjuntos: [], listas: []},
  {orden: 83, caso: 'asistencia_dia_en_curso_incluido · asistencia_metricas', p: {hoy: '2026-09-30', ahora: '09:00:00', desde: '2026-09-30', hasta: '2026-09-30', nivel: 'JORNADA', incluirDiaEnCurso: true}, esperadas: [{k: '1|TOTAL', grupo: '1', grupoNombre: 'Matutina', periodo: 'TOTAL', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 2, tardanzas: 0, ausencias: 3, presentesPorJustificacion: 0, ausenciasAutomaticas: 3, pctAsistencia: 40.0, pctTardanza: 0.0, pctAusencia: 60.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.6, promedioTardanzasPorEstudiante: 0.0}, {k: '2|TOTAL', grupo: '2', grupoNombre: 'Vespertina', periodo: 'TOTAL', diasAcademicos: 1, estudiantesActivos: 3, registrosEsperados: 3, registrosRealizados: 2, sinRegistro: 1, presentes: 1, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 33.33, pctTardanza: 33.33, pctAusencia: 0.0, pctPuntualidad: 50.0, pctCobertura: 66.67, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.33}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 84, caso: 'asistencia_mediodia · asistencia_metricas', p: {hoy: '2026-09-30', ahora: '13:00:00', desde: '2026-09-28', hasta: '2026-09-30', nivel: 'SECCION', agrupacion: 'DIA'}, esperadas: [{k: '5|2026-09-28', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', periodo: '2026-09-28', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: '5|2026-09-29', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', periodo: '2026-09-29', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 4, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 80.0, pctTardanza: 20.0, pctAusencia: 0.0, pctPuntualidad: 80.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.2}, {k: '5|2026-09-30', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', periodo: '2026-09-30', diasAcademicos: 1, estudiantesActivos: 5, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 2, tardanzas: 0, ausencias: 3, presentesPorJustificacion: 0, ausenciasAutomaticas: 3, pctAsistencia: 40.0, pctTardanza: 0.0, pctAusencia: 60.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.6, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2026-09-28', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', periodo: '2026-09-28', diasAcademicos: 1, estudiantesActivos: 3, registrosEsperados: 3, registrosRealizados: 3, sinRegistro: 0, presentes: 3, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2026-09-29', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', periodo: '2026-09-29', diasAcademicos: 1, estudiantesActivos: 3, registrosEsperados: 3, registrosRealizados: 3, sinRegistro: 0, presentes: 2, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 66.67, pctTardanza: 33.33, pctAusencia: 0.0, pctPuntualidad: 66.67, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.33}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 85, caso: 'asistencia_dos_anios_anio · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', agrupacion: 'ANIO'}, esperadas: [{k: 'INSTITUCION|2025', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2025', diasAcademicos: 25, estudiantesActivos: 9, registrosEsperados: 139, registrosRealizados: 137, sinRegistro: 2, presentes: 110, tardanzas: 16, ausencias: 11, presentesPorJustificacion: 0, ausenciasAutomaticas: 11, pctAsistencia: 79.14, pctTardanza: 11.51, pctAusencia: 7.91, pctPuntualidad: 87.3, pctCobertura: 98.56, promedioAusenciasPorEstudiante: 1.22, promedioTardanzasPorEstudiante: 1.78}, {k: 'INSTITUCION|2026', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2026', diasAcademicos: 21, estudiantesActivos: 9, registrosEsperados: 134, registrosRealizados: 133, sinRegistro: 1, presentes: 107, tardanzas: 16, ausencias: 10, presentesPorJustificacion: 0, ausenciasAutomaticas: 10, pctAsistencia: 79.85, pctTardanza: 11.94, pctAusencia: 7.46, pctPuntualidad: 86.99, pctCobertura: 99.25, promedioAusenciasPorEstudiante: 1.11, promedioTardanzasPorEstudiante: 1.78}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
    MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
    WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
      AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
      AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
      AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
      AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
      AND (desde IS NULL OR s.anio >= desde.year)
      AND (hasta IS NULL OR s.anio <= hasta.year)
    OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
    WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
    MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
    WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
      AND (hasta IS NULL OR i.fechaInicio <= hasta)
      AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
    WITH *,
         CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
         CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
    MATCH (dj:DiaAcademico)
    WHERE dj.idJornada = j.idJornada
      AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
      AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
    MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
    WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
    WITH *,
         CASE nivel
           WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
           WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
           WHEN 'GRADO'      THEN g.clave
           WHEN 'NIVEL'      THEN n.codigo
           WHEN 'JORNADA'    THEN toString(j.idJornada)
           WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
           ELSE 'INSTITUCION' END AS grupo,
         CASE nivel
           WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
           WHEN 'SECCION'    THEN s.nombre
           WHEN 'GRADO'      THEN g.nombre
           WHEN 'NIVEL'      THEN n.nombre
           WHEN 'JORNADA'    THEN j.nombre
           WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
           ELSE 'Institución' END AS grupoNombre,
         CASE agrupacion
           WHEN 'DIA'      THEN toString(dj.fecha)
           WHEN 'SEMANA'   THEN toString(dj.semana)
           WHEN 'MES'      THEN substring(toString(dj.fecha), 0, 7)
           WHEN 'BIMESTRE' THEN b.clave
           WHEN 'ANIO'     THEN toString(b.anio)
           ELSE 'TOTAL' END AS periodo
    // Registro del estudiante ese día (clave natural idEstudiante|fecha).
    OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
    WITH grupo, grupoNombre, periodo,
         count(*) AS esperados,
         count(a) AS realizados,
         count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
         count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
         count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias,
         // una justificación aprobada deja la asistencia en PRESENTE (ya está en presentes)
         count(CASE WHEN a.estado = 'PRESENTE' AND a.justificada THEN 1 END) AS presentesPorJustificacion,
         count(CASE WHEN a.metodo = 'SISTEMA' THEN 1 END) AS ausenciasAutomaticas,
         count(DISTINCT e) AS estudiantesActivos,
         count(DISTINCT dj.fecha) AS diasAcademicos
    RETURN grupo, grupoNombre, periodo, diasAcademicos, estudiantesActivos,
           esperados AS registrosEsperados,
           realizados AS registrosRealizados,
           esperados - realizados AS sinRegistro,
           presentes, tardanzas, ausencias,
           presentesPorJustificacion, ausenciasAutomaticas,
           round(100.0 * presentes / esperados, 2) AS pctAsistencia,
           round(100.0 * tardanzas / esperados, 2) AS pctTardanza,
           round(100.0 * ausencias / esperados, 2) AS pctAusencia,
           CASE WHEN presentes + tardanzas = 0 THEN null
                ELSE round(100.0 * presentes / (presentes + tardanzas), 2) END AS pctPuntualidad,
           round(100.0 * realizados / esperados, 2) AS pctCobertura,
           round(1.0 * ausencias / estudiantesActivos, 2) AS promedioAusenciasPorEstudiante,
           round(1.0 * tardanzas / estudiantesActivos, 2) AS promedioTardanzasPorEstudiante
    ORDER BY periodo, grupoNombre, grupo
  }
  RETURN collect({k: coalesce(toString(grupo), 'null') + '|' + coalesce(toString(periodo), 'null'), grupo: grupo, grupoNombre: grupoNombre, periodo: periodo, diasAcademicos: diasAcademicos, estudiantesActivos: estudiantesActivos, registrosEsperados: registrosEsperados, registrosRealizados: registrosRealizados, sinRegistro: sinRegistro, presentes: presentes, tardanzas: tardanzas, ausencias: ausencias, presentesPorJustificacion: presentesPorJustificacion, ausenciasAutomaticas: ausenciasAutomaticas, pctAsistencia: pctAsistencia, pctTardanza: pctTardanza, pctAusencia: pctAusencia, pctPuntualidad: pctPuntualidad, pctCobertura: pctCobertura, promedioAusenciasPorEstudiante: promedioAusenciasPorEstudiante, promedioTardanzasPorEstudiante: promedioTardanzasPorEstudiante}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · asistencia_operativo_dia · 3 casos
//   operativo_dia_en_curso: $p = {"hoy": "2026-09-30", "ahora": "09:00:00", "fecha": "2026-09-30"}
//   operativo_dia_sin_capturas: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "fecha": "2025-03-27", "idJornada": 1}
//   operativo_dia_incidencia_pendiente: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "fecha": "2025-03-10"}

UNWIND [
  {orden: 86, caso: 'operativo_dia_en_curso · asistencia_operativo_dia', p: {hoy: '2026-09-30', ahora: '09:00:00', fecha: '2026-09-30'}, esperadas: [{k: '1', fecha: '2026-09-30', jornada: 'Matutina', idGradoSeccion: 5, seccion: '2do Primaria, Sección A (2026) · Matutina', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', estado: 'PRESENTE', hora: '06:55:00', metodo: 'QR', justificada: false, jornadaTerminada: false, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '2', fecha: '2026-09-30', jornada: 'Matutina', idGradoSeccion: 5, seccion: '2do Primaria, Sección A (2026) · Matutina', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', estado: 'PRESENTE', hora: '07:00:00', metodo: 'QR', justificada: false, jornadaTerminada: false, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '3', fecha: '2026-09-30', jornada: 'Matutina', idGradoSeccion: 5, seccion: '2do Primaria, Sección A (2026) · Matutina', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', estado: 'AUSENTE', hora: null, metodo: 'SISTEMA', justificada: false, jornadaTerminada: false, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '4', fecha: '2026-09-30', jornada: 'Matutina', idGradoSeccion: 5, seccion: '2do Primaria, Sección A (2026) · Matutina', idEstudiante: 4, codigoPersonal: 'E-04', estudiante: 'Diego Soto', estado: 'AUSENTE', hora: null, metodo: 'SISTEMA', justificada: false, jornadaTerminada: false, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '10', fecha: '2026-09-30', jornada: 'Matutina', idGradoSeccion: 5, seccion: '2do Primaria, Sección A (2026) · Matutina', idEstudiante: 10, codigoPersonal: 'E-10', estudiante: 'Jorge Vega', estado: 'AUSENTE', hora: null, metodo: 'SISTEMA', justificada: false, jornadaTerminada: false, cierreEjecutado: true, incidenciasAprobadas: 1, incidenciasPendientes: 0, clasificaciones: ['MENOR']}, {k: '6', fecha: '2026-09-30', jornada: 'Vespertina', idGradoSeccion: 6, seccion: '2do Básico, Sección A (2026) · Vespertina', idEstudiante: 6, codigoPersonal: 'E-06', estudiante: 'Fabio Gómez', estado: 'PRESENTE', hora: '12:50:00', metodo: 'QR', justificada: false, jornadaTerminada: false, cierreEjecutado: false, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '7', fecha: '2026-09-30', jornada: 'Vespertina', idGradoSeccion: 6, seccion: '2do Básico, Sección A (2026) · Vespertina', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', estado: 'TARDE', hora: '13:25:00', metodo: 'QR', justificada: false, jornadaTerminada: false, cierreEjecutado: false, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '8', fecha: '2026-09-30', jornada: 'Vespertina', idGradoSeccion: 6, seccion: '2do Básico, Sección A (2026) · Vespertina', idEstudiante: 8, codigoPersonal: 'E-08', estudiante: 'Hugo Castro', estado: 'SIN_REGISTRO', hora: null, metodo: null, justificada: false, jornadaTerminada: false, cierreEjecutado: false, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}], exactas: ['fecha', 'jornada', 'idGradoSeccion', 'seccion', 'idEstudiante', 'codigoPersonal', 'estudiante', 'estado', 'hora', 'metodo', 'justificada', 'jornadaTerminada', 'cierreEjecutado', 'incidenciasAprobadas', 'incidenciasPendientes'], aprox: [], aprox4: [], conjuntos: ['clasificaciones'], listas: []},
  {orden: 87, caso: 'operativo_dia_sin_capturas · asistencia_operativo_dia', p: {hoy: '2026-10-01', ahora: '06:00:00', fecha: '2025-03-27', idJornada: 1}, esperadas: [{k: '1', fecha: '2025-03-27', jornada: 'Matutina', idGradoSeccion: 1, seccion: '1ro Primaria, Sección A (2025) · Matutina', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', estado: 'PRESENTE', hora: '06:55:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '2', fecha: '2025-03-27', jornada: 'Matutina', idGradoSeccion: 1, seccion: '1ro Primaria, Sección A (2025) · Matutina', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', estado: 'PRESENTE', hora: '07:02:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '5', fecha: '2025-03-27', jornada: 'Matutina', idGradoSeccion: 2, seccion: '1ro Primaria, Sección B (2025) · Matutina', idEstudiante: 5, codigoPersonal: 'E-05', estudiante: 'Elena Pérez', estado: 'AUSENTE', hora: null, metodo: 'SISTEMA', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '3', fecha: '2025-03-27', jornada: 'Matutina', idGradoSeccion: 2, seccion: '1ro Primaria, Sección B (2025) · Matutina', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', estado: 'AUSENTE', hora: null, metodo: 'SISTEMA', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}], exactas: ['fecha', 'jornada', 'idGradoSeccion', 'seccion', 'idEstudiante', 'codigoPersonal', 'estudiante', 'estado', 'hora', 'metodo', 'justificada', 'jornadaTerminada', 'cierreEjecutado', 'incidenciasAprobadas', 'incidenciasPendientes'], aprox: [], aprox4: [], conjuntos: ['clasificaciones'], listas: []},
  {orden: 88, caso: 'operativo_dia_incidencia_pendiente · asistencia_operativo_dia', p: {hoy: '2026-10-01', ahora: '06:00:00', fecha: '2025-03-10'}, esperadas: [{k: '1', fecha: '2025-03-10', jornada: 'Matutina', idGradoSeccion: 1, seccion: '1ro Primaria, Sección A (2025) · Matutina', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', estado: 'PRESENTE', hora: '06:55:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '2', fecha: '2025-03-10', jornada: 'Matutina', idGradoSeccion: 1, seccion: '1ro Primaria, Sección A (2025) · Matutina', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', estado: 'TARDE', hora: '07:25:00', metodo: 'QR', justificada: true, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '3', fecha: '2025-03-10', jornada: 'Matutina', idGradoSeccion: 1, seccion: '1ro Primaria, Sección A (2025) · Matutina', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', estado: 'PRESENTE', hora: '06:58:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '4', fecha: '2025-03-10', jornada: 'Matutina', idGradoSeccion: 2, seccion: '1ro Primaria, Sección B (2025) · Matutina', idEstudiante: 4, codigoPersonal: 'E-04', estudiante: 'Diego Soto', estado: 'PRESENTE', hora: '07:05:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '5', fecha: '2025-03-10', jornada: 'Matutina', idGradoSeccion: 2, seccion: '1ro Primaria, Sección B (2025) · Matutina', idEstudiante: 5, codigoPersonal: 'E-05', estudiante: 'Elena Pérez', estado: 'PRESENTE', hora: '06:50:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}, {k: '6', fecha: '2025-03-10', jornada: 'Vespertina', idGradoSeccion: 3, seccion: '1ro Básico, Sección A (2025) · Vespertina', idEstudiante: 6, codigoPersonal: 'E-06', estudiante: 'Fabio Gómez', estado: 'PRESENTE', hora: '12:55:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 1, clasificaciones: []}, {k: '7', fecha: '2025-03-10', jornada: 'Vespertina', idGradoSeccion: 3, seccion: '1ro Básico, Sección A (2025) · Vespertina', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', estado: 'PRESENTE', hora: '12:59:00', metodo: 'QR', justificada: false, jornadaTerminada: true, cierreEjecutado: true, incidenciasAprobadas: 0, incidenciasPendientes: 0, clasificaciones: []}], exactas: ['fecha', 'jornada', 'idGradoSeccion', 'seccion', 'idEstudiante', 'codigoPersonal', 'estudiante', 'estado', 'hora', 'metodo', 'justificada', 'jornadaTerminada', 'cierreEjecutado', 'incidenciasAprobadas', 'incidenciasPendientes'], aprox: [], aprox4: [], conjuntos: ['clasificaciones'], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.fecha), date({timezone: 'America/Guatemala'})) AS fecha,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora
    MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
    WHERE s.anio = fecha.year
      AND (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
      AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
      AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
      AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
    OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
    WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
    MATCH (dj:DiaJornada {clave: toString(j.idJornada) + '|' + toString(fecha)})
    WHERE dj:DiaAcademico
    MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
    WHERE i.fechaInicio <= fecha AND i.fechaFinEfectiva >= fecha
      AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
    OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(fecha)})
    CALL (e, fecha) {
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(:Actitudinal)-[:INCLUYE]->(inc:Incidencia)
      WHERE inc.fecha = fecha AND inc.estado IN ['APROBADA', 'PENDIENTE']
      RETURN count(CASE WHEN inc.estado = 'APROBADA' THEN 1 END) AS incidenciasAprobadas,
             count(CASE WHEN inc.estado = 'PENDIENTE' THEN 1 END) AS incidenciasPendientes,
             collect(CASE WHEN inc.estado = 'APROBADA' THEN inc.clasificacion END) AS clasificaciones
    }
    RETURN toString(fecha) AS fecha, j.nombre AS jornada, s.idGradoSeccion AS idGradoSeccion, s.nombre AS seccion,
           e.idEstudiante AS idEstudiante, e.codigoPersonal AS codigoPersonal, e.nombreCompleto AS estudiante,
           coalesce(a.estado, 'SIN_REGISTRO') AS estado,
           toString(a.hora) AS hora,
           a.metodo AS metodo,
           coalesce(a.justificada, false) AS justificada,
           (fecha < hoy OR (fecha = hoy AND ahora >= j.horaFin)) AS jornadaTerminada,
           dj.cerrado AS cierreEjecutado,
           incidenciasAprobadas, incidenciasPendientes, clasificaciones
    ORDER BY jornada, seccion, estudiante
  }
  RETURN collect({k: coalesce(toString(idEstudiante), 'null'), fecha: fecha, jornada: jornada, idGradoSeccion: idGradoSeccion, seccion: seccion, idEstudiante: idEstudiante, codigoPersonal: codigoPersonal, estudiante: estudiante, estado: estado, hora: hora, metodo: metodo, justificada: justificada, jornadaTerminada: jornadaTerminada, cierreEjecutado: cierreEjecutado, incidenciasAprobadas: incidenciasAprobadas, incidenciasPendientes: incidenciasPendientes, clasificaciones: clasificaciones}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · incidencias_metricas · 8 casos
//   incidencias_2025_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "SECCION"}
//   incidencias_2025_seccion_resta: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "SECCION", "movimiento": "RESTA"}
//   incidencias_2025_institucion_suma: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "movimiento": "SUMA"}
//   incidencias_bimestral_nivel: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 1, "nivel": "NIVEL"}
//   incidencias_2026_semana: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "agrupacion": "SEMANA"}
//   incidencias_grado_dia: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "GRADO", "agrupacion": "DIA"}
//   incidencias_dia_en_curso: $p = {"hoy": "2026-09-30", "ahora": "09:00:00", "desde": "2026-09-28", "hasta": "2026-09-30", "nivel": "SECCION"}
//   incidencias_estudiante_mes: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31", "nivel": "ESTUDIANTE", "agrupacion": "MES"}

UNWIND [
  {orden: 89, caso: 'incidencias_2025_seccion · incidencias_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'SECCION'}, esperadas: [{k: '1|TOTAL', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: 'TOTAL', estudiantesActivos: 3, diasAcademicos: 18, totalIncidencias: 9, incidenciasPositivas: 2, incidenciasNegativas: 7, graves: 1, moderadas: 1, menores: 5, reconocimientos: 2, puntosPositivos: 1.5, puntosNegativos: 8.25, incidenciasAlcance: 9, afectados: 3, reincidentes: 3, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 3.0, incidenciasPor100: 300.0, frecuenciaPorDia: 0.5, diasConIncidencias: 7, diasSinIncidencias: 11}, {k: '2|TOTAL', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: 'TOTAL', estudiantesActivos: 3, diasAcademicos: 18, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 1, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 1.5, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 33.33, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 33.33, frecuenciaPorDia: 0.0556, diasConIncidencias: 1, diasSinIncidencias: 17}, {k: '3|TOTAL', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', periodo: 'TOTAL', estudiantesActivos: 3, diasAcademicos: 19, totalIncidencias: 5, incidenciasPositivas: 1, incidenciasNegativas: 4, graves: 1, moderadas: 2, menores: 1, reconocimientos: 1, puntosPositivos: 0.25, puntosNegativos: 7.25, incidenciasAlcance: 5, afectados: 2, reincidentes: 2, tasaAfectados: 66.67, pctReincidencia: 100.0, promedioPorAfectado: 2.5, incidenciasPor100: 166.67, frecuenciaPorDia: 0.2632, diasConIncidencias: 5, diasSinIncidencias: 14}, {k: '4|TOTAL', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: 'TOTAL', estudiantesActivos: 1, diasAcademicos: 5, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.25, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 100.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 100.0, frecuenciaPorDia: 0.2, diasConIncidencias: 1, diasSinIncidencias: 4}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []},
  {orden: 90, caso: 'incidencias_2025_seccion_resta · incidencias_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'SECCION', movimiento: 'RESTA'}, esperadas: [{k: '1|TOTAL', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: 'TOTAL', estudiantesActivos: 3, diasAcademicos: 18, totalIncidencias: 9, incidenciasPositivas: 2, incidenciasNegativas: 7, graves: 1, moderadas: 1, menores: 5, reconocimientos: 2, puntosPositivos: 1.5, puntosNegativos: 8.25, incidenciasAlcance: 7, afectados: 3, reincidentes: 3, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 2.33, incidenciasPor100: 233.33, frecuenciaPorDia: 0.3889, diasConIncidencias: 5, diasSinIncidencias: 13}, {k: '2|TOTAL', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: 'TOTAL', estudiantesActivos: 3, diasAcademicos: 18, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 1, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 1.5, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 33.33, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 33.33, frecuenciaPorDia: 0.0556, diasConIncidencias: 1, diasSinIncidencias: 17}, {k: '3|TOTAL', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', periodo: 'TOTAL', estudiantesActivos: 3, diasAcademicos: 19, totalIncidencias: 5, incidenciasPositivas: 1, incidenciasNegativas: 4, graves: 1, moderadas: 2, menores: 1, reconocimientos: 1, puntosPositivos: 0.25, puntosNegativos: 7.25, incidenciasAlcance: 4, afectados: 2, reincidentes: 1, tasaAfectados: 66.67, pctReincidencia: 50.0, promedioPorAfectado: 2.0, incidenciasPor100: 133.33, frecuenciaPorDia: 0.2105, diasConIncidencias: 4, diasSinIncidencias: 15}, {k: '4|TOTAL', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: 'TOTAL', estudiantesActivos: 1, diasAcademicos: 5, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.25, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 100.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 100.0, frecuenciaPorDia: 0.2, diasConIncidencias: 1, diasSinIncidencias: 4}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []},
  {orden: 91, caso: 'incidencias_2025_institucion_suma · incidencias_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, movimiento: 'SUMA'}, esperadas: [{k: 'INSTITUCION|TOTAL', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: 'TOTAL', estudiantesActivos: 9, diasAcademicos: 25, totalIncidencias: 16, incidenciasPositivas: 3, incidenciasNegativas: 13, graves: 2, moderadas: 4, menores: 7, reconocimientos: 3, puntosPositivos: 1.75, puntosNegativos: 17.25, incidenciasAlcance: 3, afectados: 3, reincidentes: 0, tasaAfectados: 33.33, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 33.33, frecuenciaPorDia: 0.12, diasConIncidencias: 3, diasSinIncidencias: 22}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []},
  {orden: 92, caso: 'incidencias_bimestral_nivel · incidencias_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 1, nivel: 'NIVEL'}, esperadas: [{k: 'PRI|TOTAL', grupo: 'PRI', grupoNombre: 'Primaria', periodo: 'TOTAL', estudiantesActivos: 5, diasAcademicos: 4, totalIncidencias: 3, incidenciasPositivas: 1, incidenciasNegativas: 2, graves: 0, moderadas: 1, menores: 1, reconocimientos: 1, puntosPositivos: 1.0, puntosNegativos: 2.5, incidenciasAlcance: 3, afectados: 2, reincidentes: 1, tasaAfectados: 40.0, pctReincidencia: 50.0, promedioPorAfectado: 1.5, incidenciasPor100: 60.0, frecuenciaPorDia: 0.75, diasConIncidencias: 2, diasSinIncidencias: 2}, {k: 'BAS|TOTAL', grupo: 'BAS', grupoNombre: 'Básico', periodo: 'TOTAL', estudiantesActivos: 2, diasAcademicos: 7, totalIncidencias: 2, incidenciasPositivas: 0, incidenciasNegativas: 2, graves: 0, moderadas: 2, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 3.0, incidenciasAlcance: 2, afectados: 1, reincidentes: 1, tasaAfectados: 50.0, pctReincidencia: 100.0, promedioPorAfectado: 2.0, incidenciasPor100: 100.0, frecuenciaPorDia: 0.2857, diasConIncidencias: 2, diasSinIncidencias: 5}, {k: 'DIV|TOTAL', grupo: 'DIV', grupoNombre: 'Diversificado', periodo: 'TOTAL', estudiantesActivos: 1, diasAcademicos: 2, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.25, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 100.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 100.0, frecuenciaPorDia: 0.5, diasConIncidencias: 1, diasSinIncidencias: 1}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []},
  {orden: 93, caso: 'incidencias_2026_semana · incidencias_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, agrupacion: 'SEMANA'}, esperadas: [{k: 'INSTITUCION|2026-09-07', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2026-09-07', estudiantesActivos: 8, diasAcademicos: 6, totalIncidencias: 2, incidenciasPositivas: 0, incidenciasNegativas: 2, graves: 1, moderadas: 1, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 4.5, incidenciasAlcance: 2, afectados: 2, reincidentes: 0, tasaAfectados: 25.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 25.0, frecuenciaPorDia: 0.3333, diasConIncidencias: 2, diasSinIncidencias: 4}, {k: 'INSTITUCION|2026-09-14', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2026-09-14', estudiantesActivos: 9, diasAcademicos: 5, totalIncidencias: 2, incidenciasPositivas: 1, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 1, puntosPositivos: 1.0, puntosNegativos: 1.0, incidenciasAlcance: 2, afectados: 1, reincidentes: 1, tasaAfectados: 11.11, pctReincidencia: 100.0, promedioPorAfectado: 2.0, incidenciasPor100: 22.22, frecuenciaPorDia: 0.4, diasConIncidencias: 2, diasSinIncidencias: 3}, {k: 'INSTITUCION|2026-09-21', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2026-09-21', estudiantesActivos: 9, diasAcademicos: 6, totalIncidencias: 2, incidenciasPositivas: 0, incidenciasNegativas: 2, graves: 0, moderadas: 1, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 2.5, incidenciasAlcance: 2, afectados: 2, reincidentes: 0, tasaAfectados: 22.22, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 22.22, frecuenciaPorDia: 0.3333, diasConIncidencias: 2, diasSinIncidencias: 4}, {k: 'INSTITUCION|2026-09-28', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2026-09-28', estudiantesActivos: 8, diasAcademicos: 3, totalIncidencias: 3, incidenciasPositivas: 0, incidenciasNegativas: 3, graves: 0, moderadas: 1, menores: 2, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 2.75, incidenciasAlcance: 3, afectados: 2, reincidentes: 1, tasaAfectados: 25.0, pctReincidencia: 50.0, promedioPorAfectado: 1.5, incidenciasPor100: 37.5, frecuenciaPorDia: 1.0, diasConIncidencias: 2, diasSinIncidencias: 1}, {k: 'INSTITUCION|2026-08-31', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: '2026-08-31', estudiantesActivos: 1, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []},
  {orden: 94, caso: 'incidencias_grado_dia · incidencias_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'GRADO', agrupacion: 'DIA'}, esperadas: [{k: 'PRI-1|2025-03-03', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-03', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-04', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-04', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 2, incidenciasPositivas: 0, incidenciasNegativas: 2, graves: 0, moderadas: 1, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 2.5, incidenciasAlcance: 2, afectados: 2, reincidentes: 0, tasaAfectados: 40.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 40.0, frecuenciaPorDia: 2.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-06', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-06', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 1, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 1, puntosPositivos: 1.0, puntosNegativos: 0.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 20.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 20.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-07', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-07', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-10', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-10', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-11', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-11', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.5, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 20.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 20.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-12', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-12', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 1.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 20.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 20.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-13', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-13', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-14', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-14', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-17', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-17', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-18', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-18', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 1, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 3.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 20.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 20.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-19', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-19', estudiantesActivos: 5, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 1, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 1.5, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 20.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 20.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-20', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-20', estudiantesActivos: 4, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-24', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-24', estudiantesActivos: 4, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 1.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 25.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 25.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-25', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-25', estudiantesActivos: 4, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 1, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 1, puntosPositivos: 0.5, puntosNegativos: 0.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 25.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 25.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'PRI-1|2025-03-26', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-26', estudiantesActivos: 4, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-27', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-27', estudiantesActivos: 4, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-28', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-28', estudiantesActivos: 4, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-03', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-03', estudiantesActivos: 2, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-04', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-04', estudiantesActivos: 2, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-05', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-05', estudiantesActivos: 2, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 1, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 2.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 50.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 50.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'BAS-1|2025-03-06', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-06', estudiantesActivos: 2, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 1, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 1.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 50.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 50.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'BAS-1|2025-03-07', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-07', estudiantesActivos: 2, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-10', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-10', estudiantesActivos: 2, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-11', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-11', estudiantesActivos: 2, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-12', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-12', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-14', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-14', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.25, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 33.33, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 33.33, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'BAS-1|2025-03-17', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-17', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 1, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 1, puntosPositivos: 0.25, puntosNegativos: 0.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 33.33, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 33.33, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'BAS-1|2025-03-18', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-18', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-19', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-19', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-20', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-20', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 1, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 4.0, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 33.33, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 33.33, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'BAS-1|2025-03-24', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-24', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-25', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-25', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-26', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-26', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-27', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-27', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-28', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-28', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'BAS-1|2025-03-31', grupo: 'BAS-1', grupoNombre: '1ro Básico', periodo: '2025-03-31', estudiantesActivos: 3, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'DIV-1|2025-03-01', grupo: 'DIV-1', grupoNombre: '4to Diversificado', periodo: '2025-03-01', estudiantesActivos: 1, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'DIV-1|2025-03-08', grupo: 'DIV-1', grupoNombre: '4to Diversificado', periodo: '2025-03-08', estudiantesActivos: 1, diasAcademicos: 1, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.25, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 100.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 100.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 0}, {k: 'DIV-1|2025-03-15', grupo: 'DIV-1', grupoNombre: '4to Diversificado', periodo: '2025-03-15', estudiantesActivos: 1, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'DIV-1|2025-03-22', grupo: 'DIV-1', grupoNombre: '4to Diversificado', periodo: '2025-03-22', estudiantesActivos: 1, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'DIV-1|2025-03-29', grupo: 'DIV-1', grupoNombre: '4to Diversificado', periodo: '2025-03-29', estudiantesActivos: 1, diasAcademicos: 1, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 1}, {k: 'PRI-1|2025-03-29', grupo: 'PRI-1', grupoNombre: '1ro Primaria', periodo: '2025-03-29', estudiantesActivos: 0, diasAcademicos: 0, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.25, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: null, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: null, frecuenciaPorDia: null, diasConIncidencias: 0, diasSinIncidencias: null}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []},
  {orden: 95, caso: 'incidencias_dia_en_curso · incidencias_metricas', p: {hoy: '2026-09-30', ahora: '09:00:00', desde: '2026-09-28', hasta: '2026-09-30', nivel: 'SECCION'}, esperadas: [{k: '5|TOTAL', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', periodo: 'TOTAL', estudiantesActivos: 5, diasAcademicos: 2, totalIncidencias: 2, incidenciasPositivas: 0, incidenciasNegativas: 2, graves: 0, moderadas: 1, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 2.25, incidenciasAlcance: 2, afectados: 1, reincidentes: 1, tasaAfectados: 20.0, pctReincidencia: 100.0, promedioPorAfectado: 2.0, incidenciasPor100: 40.0, frecuenciaPorDia: 1.0, diasConIncidencias: 1, diasSinIncidencias: 1}, {k: '6|TOTAL', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', periodo: 'TOTAL', estudiantesActivos: 3, diasAcademicos: 2, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.5, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 33.33, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 33.33, frecuenciaPorDia: 0.5, diasConIncidencias: 1, diasSinIncidencias: 1}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []},
  {orden: 96, caso: 'incidencias_estudiante_mes · incidencias_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', nivel: 'ESTUDIANTE', agrupacion: 'MES'}, esperadas: [{k: '1|2025-03', grupo: '1', grupoNombre: 'Ana López (E-01)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 18, totalIncidencias: 3, incidenciasPositivas: 1, incidenciasNegativas: 2, graves: 0, moderadas: 0, menores: 2, reconocimientos: 1, puntosPositivos: 0.5, puntosNegativos: 1.25, incidenciasAlcance: 3, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 3.0, incidenciasPor100: 300.0, frecuenciaPorDia: 0.1667, diasConIncidencias: 2, diasSinIncidencias: 16}, {k: '2|2025-03', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 18, totalIncidencias: 4, incidenciasPositivas: 1, incidenciasNegativas: 3, graves: 1, moderadas: 1, menores: 1, reconocimientos: 1, puntosPositivos: 1.0, puntosNegativos: 5.5, incidenciasAlcance: 4, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 4.0, incidenciasPor100: 400.0, frecuenciaPorDia: 0.2222, diasConIncidencias: 4, diasSinIncidencias: 14}, {k: '3|2025-03', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 18, totalIncidencias: 3, incidenciasPositivas: 0, incidenciasNegativas: 3, graves: 0, moderadas: 1, menores: 2, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 3.0, incidenciasAlcance: 3, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 3.0, incidenciasPor100: 300.0, frecuenciaPorDia: 0.1667, diasConIncidencias: 3, diasSinIncidencias: 15}, {k: '4|2025-03', grupo: '4', grupoNombre: 'Diego Soto (E-04)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 12, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 12}, {k: '5|2025-03', grupo: '5', grupoNombre: 'Elena Pérez (E-05)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 18, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 18}, {k: '6|2025-03', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 19, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 19}, {k: '7|2025-03', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 19, totalIncidencias: 3, incidenciasPositivas: 0, incidenciasNegativas: 3, graves: 1, moderadas: 2, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 7.0, incidenciasAlcance: 3, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 3.0, incidenciasPor100: 300.0, frecuenciaPorDia: 0.1579, diasConIncidencias: 3, diasSinIncidencias: 16}, {k: '9|2025-03', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 5, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.25, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 100.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 100.0, frecuenciaPorDia: 0.2, diasConIncidencias: 1, diasSinIncidencias: 4}, {k: '8|2025-03', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03', estudiantesActivos: 1, diasAcademicos: 12, totalIncidencias: 2, incidenciasPositivas: 1, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 1, puntosPositivos: 0.25, puntosNegativos: 0.25, incidenciasAlcance: 2, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 2.0, incidenciasPor100: 200.0, frecuenciaPorDia: 0.1667, diasConIncidencias: 2, diasSinIncidencias: 10}, {k: '1|2026-09', grupo: '1', grupoNombre: 'Ana López (E-01)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 17, totalIncidencias: 3, incidenciasPositivas: 1, incidenciasNegativas: 2, graves: 1, moderadas: 0, menores: 1, reconocimientos: 1, puntosPositivos: 1.0, puntosNegativos: 4.0, incidenciasAlcance: 3, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 3.0, incidenciasPor100: 300.0, frecuenciaPorDia: 0.1765, diasConIncidencias: 3, diasSinIncidencias: 14}, {k: '2|2026-09', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 17, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.5, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 100.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 100.0, frecuenciaPorDia: 0.0588, diasConIncidencias: 1, diasSinIncidencias: 16}, {k: '3|2026-09', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 17, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 17}, {k: '4|2026-09', grupo: '4', grupoNombre: 'Diego Soto (E-04)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 17, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 17}, {k: '6|2026-09', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 17, totalIncidencias: 1, incidenciasPositivas: 0, incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.5, incidenciasAlcance: 1, afectados: 1, reincidentes: 0, tasaAfectados: 100.0, pctReincidencia: 0.0, promedioPorAfectado: 1.0, incidenciasPor100: 100.0, frecuenciaPorDia: 0.0588, diasConIncidencias: 1, diasSinIncidencias: 16}, {k: '7|2026-09', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 17, totalIncidencias: 2, incidenciasPositivas: 0, incidenciasNegativas: 2, graves: 0, moderadas: 2, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 3.5, incidenciasAlcance: 2, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 2.0, incidenciasPor100: 200.0, frecuenciaPorDia: 0.1176, diasConIncidencias: 2, diasSinIncidencias: 15}, {k: '8|2026-09', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 17, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 17}, {k: '9|2026-09', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 4, totalIncidencias: 0, incidenciasPositivas: 0, incidenciasNegativas: 0, graves: 0, moderadas: 0, menores: 0, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 0.0, incidenciasAlcance: 0, afectados: 0, reincidentes: 0, tasaAfectados: 0.0, pctReincidencia: null, promedioPorAfectado: null, incidenciasPor100: 0.0, frecuenciaPorDia: 0.0, diasConIncidencias: 0, diasSinIncidencias: 4}, {k: '10|2026-09', grupo: '10', grupoNombre: 'Jorge Vega (E-10)', periodo: '2026-09', estudiantesActivos: 1, diasAcademicos: 11, totalIncidencias: 2, incidenciasPositivas: 0, incidenciasNegativas: 2, graves: 0, moderadas: 1, menores: 1, reconocimientos: 0, puntosPositivos: 0.0, puntosNegativos: 2.25, incidenciasAlcance: 2, afectados: 1, reincidentes: 1, tasaAfectados: 100.0, pctReincidencia: 100.0, promedioPorAfectado: 2.0, incidenciasPor100: 200.0, frecuenciaPorDia: 0.1818, diasConIncidencias: 2, diasSinIncidencias: 9}], exactas: ['grupo', 'grupoNombre', 'periodo', 'estudiantesActivos', 'diasAcademicos', 'totalIncidencias', 'incidenciasPositivas', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'reconocimientos', 'incidenciasAlcance', 'afectados', 'reincidentes', 'diasConIncidencias', 'diasSinIncidencias'], aprox: ['puntosPositivos', 'puntosNegativos', 'tasaAfectados', 'pctReincidencia', 'promedioPorAfectado', 'incidenciasPor100'], aprox4: ['frecuenciaPorDia'], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Población del grupo
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      WITH *,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre,
           CASE agrupacion
             WHEN 'DIA'      THEN toString(dj.fecha)
             WHEN 'SEMANA'   THEN toString(dj.semana)
             WHEN 'MES'      THEN substring(toString(dj.fecha), 0, 7)
             WHEN 'BIMESTRE' THEN b.clave
             WHEN 'ANIO'     THEN toString(b.anio)
             ELSE 'TOTAL' END AS periodo
      RETURN grupo, grupoNombre, periodo,
             count(DISTINCT e) AS activos, count(DISTINCT dj.fecha) AS dias,
             0 AS total, 0 AS positivas, 0 AS negativas, 0 AS graves, 0 AS moderadas, 0 AS menores,
             0 AS reconocimientos, 0.0 AS puntosPositivos, 0.0 AS puntosNegativos,
             0 AS incidenciasAlcance, 0 AS afectados, 0 AS reincidentes, [] AS fechas
      UNION ALL
      // Incidencias aprobadas, primero por estudiante y luego por grupo
      MATCH (inc:Incidencia {estado: 'APROBADA'})-[:EN_DIA]->(dj:DiaJornada)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE (desde IS NULL OR dj.fecha >= desde)
        AND (hasta IS NULL OR dj.fecha <= hasta)
        AND (idPeriodo IS NULL OR b.idPeriodo = idPeriodo)
      MATCH (inc)-[:EN_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
            (s)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico),
            (i)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      WITH *,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre,
           CASE agrupacion
             WHEN 'DIA'      THEN toString(dj.fecha)
             WHEN 'SEMANA'   THEN toString(dj.semana)
             WHEN 'MES'      THEN substring(toString(dj.fecha), 0, 7)
             WHEN 'BIMESTRE' THEN b.clave
             WHEN 'ANIO'     THEN toString(b.anio)
             ELSE 'TOTAL' END AS periodo,
           (movimiento IS NULL OR inc.movimiento = movimiento) AS enAlcance,
           (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin))) AS diaTerminado
      WITH grupo, grupoNombre, periodo, e,
           count(*) AS nTotal,
           count(CASE WHEN inc.movimiento = 'SUMA' THEN 1 END) AS nPositivas,
           count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS nNegativas,
           count(CASE WHEN inc.clasificacion = 'GRAVE' THEN 1 END) AS nGraves,
           count(CASE WHEN inc.clasificacion = 'MODERADA' THEN 1 END) AS nModeradas,
           count(CASE WHEN inc.clasificacion = 'MENOR' THEN 1 END) AS nMenores,
           count(CASE WHEN inc.clasificacion = 'RECONOCIMIENTO' THEN 1 END) AS nReconocimientos,
           sum(CASE WHEN inc.movimiento = 'SUMA' THEN inc.puntos ELSE 0.0 END) AS ptsPositivos,
           sum(CASE WHEN inc.movimiento = 'RESTA' THEN inc.puntos ELSE 0.0 END) AS ptsNegativos,
           count(CASE WHEN enAlcance THEN 1 END) AS nAlcance,
           collect(DISTINCT CASE WHEN enAlcance AND diaTerminado AND dj:DiaAcademico THEN dj.fecha END) AS fechasEstudiante
      RETURN grupo, grupoNombre, periodo, 0 AS activos, 0 AS dias,
             sum(nTotal) AS total, sum(nPositivas) AS positivas, sum(nNegativas) AS negativas,
             sum(nGraves) AS graves, sum(nModeradas) AS moderadas, sum(nMenores) AS menores,
             sum(nReconocimientos) AS reconocimientos,
             sum(ptsPositivos) AS puntosPositivos, sum(ptsNegativos) AS puntosNegativos,
             sum(nAlcance) AS incidenciasAlcance,
             count(CASE WHEN nAlcance >= 1 THEN 1 END) AS afectados,
             count(CASE WHEN nAlcance >= 2 THEN 1 END) AS reincidentes,
             reduce(t = [], l IN collect(fechasEstudiante) | t + [f IN l WHERE NOT f IN t]) AS fechas
    }
    WITH grupo, grupoNombre, periodo,
         sum(activos) AS estudiantesActivos, sum(dias) AS diasAcademicos,
         sum(total) AS totalIncidencias, sum(positivas) AS incidenciasPositivas, sum(negativas) AS incidenciasNegativas,
         sum(graves) AS graves, sum(moderadas) AS moderadas, sum(menores) AS menores,
         sum(reconocimientos) AS reconocimientos,
         sum(puntosPositivos) AS puntosPositivos, sum(puntosNegativos) AS puntosNegativos,
         sum(incidenciasAlcance) AS incidenciasAlcance, sum(afectados) AS afectados, sum(reincidentes) AS reincidentes,
         reduce(t = 0, l IN collect(fechas) | t + size(l)) AS diasConIncidencias
    RETURN grupo, grupoNombre, periodo, estudiantesActivos, diasAcademicos,
           totalIncidencias, incidenciasPositivas, incidenciasNegativas,
           graves, moderadas, menores, reconocimientos,
           round(puntosPositivos, 2) AS puntosPositivos,
           round(puntosNegativos, 2) AS puntosNegativos,
           incidenciasAlcance, afectados, reincidentes,
           CASE WHEN estudiantesActivos > 0 THEN round(100.0 * afectados / estudiantesActivos, 2) END AS tasaAfectados,
           CASE WHEN afectados > 0 THEN round(100.0 * reincidentes / afectados, 2) END AS pctReincidencia,
           CASE WHEN afectados > 0 THEN round(1.0 * incidenciasAlcance / afectados, 2) END AS promedioPorAfectado,
           CASE WHEN estudiantesActivos > 0 THEN round(100.0 * incidenciasAlcance / estudiantesActivos, 2) END AS incidenciasPor100,
           CASE WHEN diasAcademicos > 0 THEN round(1.0 * incidenciasAlcance / diasAcademicos, 4) END AS frecuenciaPorDia,
           diasConIncidencias,
           CASE WHEN diasAcademicos > 0 THEN diasAcademicos - diasConIncidencias END AS diasSinIncidencias
    ORDER BY periodo, grupoNombre, grupo
  }
  RETURN collect({k: coalesce(toString(grupo), 'null') + '|' + coalesce(toString(periodo), 'null'), grupo: grupo, grupoNombre: grupoNombre, periodo: periodo, estudiantesActivos: estudiantesActivos, diasAcademicos: diasAcademicos, totalIncidencias: totalIncidencias, incidenciasPositivas: incidenciasPositivas, incidenciasNegativas: incidenciasNegativas, graves: graves, moderadas: moderadas, menores: menores, reconocimientos: reconocimientos, puntosPositivos: puntosPositivos, puntosNegativos: puntosNegativos, incidenciasAlcance: incidenciasAlcance, afectados: afectados, reincidentes: reincidentes, tasaAfectados: tasaAfectados, pctReincidencia: pctReincidencia, promedioPorAfectado: promedioPorAfectado, incidenciasPor100: incidenciasPor100, frecuenciaPorDia: frecuenciaPorDia, diasConIncidencias: diasConIncidencias, diasSinIncidencias: diasSinIncidencias}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · incidencias_variacion · 4 casos
//   variacion_bimestre_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 3, "nivel": "SECCION"}
//   variacion_anual_institucion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026}
//   variacion_fechas_jornada: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-03-17", "hasta": "2025-03-23", "nivel": "JORNADA"}
//   variacion_bimestre_resta_grado: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 5, "nivel": "GRADO", "movimiento": "RESTA"}

UNWIND [
  {orden: 97, caso: 'variacion_bimestre_seccion · incidencias_variacion', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 3, nivel: 'SECCION'}, esperadas: [{k: '1', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', incidencias: 1, incidenciasAnterior: 2, variacionAbsoluta: -1, variacionPorcentual: -50.0, negativas: 1, negativasAnterior: 2, puntos: 3.0, puntosAnterior: 1.5, variacionPuntos: 1.5, variacionPuntosPorcentual: 100.0, estudiantesAfectados: 1, estudiantesAfectadosAnterior: 2}, {k: '2', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', incidencias: 1, incidenciasAnterior: 0, variacionAbsoluta: 1, variacionPorcentual: null, negativas: 1, negativasAnterior: 0, puntos: 1.5, puntosAnterior: 0.0, variacionPuntos: 1.5, variacionPuntosPorcentual: null, estudiantesAfectados: 1, estudiantesAfectadosAnterior: 0}, {k: '3', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', incidencias: 1, incidenciasAnterior: 2, variacionAbsoluta: -1, variacionPorcentual: -50.0, negativas: 1, negativasAnterior: 1, puntos: 4.0, puntosAnterior: 0.5, variacionPuntos: 3.5, variacionPuntosPorcentual: 700.0, estudiantesAfectados: 1, estudiantesAfectadosAnterior: 1}], exactas: ['grupo', 'grupoNombre', 'incidencias', 'incidenciasAnterior', 'variacionAbsoluta', 'negativas', 'negativasAnterior', 'estudiantesAfectados', 'estudiantesAfectadosAnterior'], aprox: ['variacionPorcentual', 'puntos', 'puntosAnterior', 'variacionPuntos', 'variacionPuntosPorcentual'], aprox4: [], conjuntos: [], listas: []},
  {orden: 98, caso: 'variacion_anual_institucion · incidencias_variacion', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026}, esperadas: [{k: 'INSTITUCION', grupo: 'INSTITUCION', grupoNombre: 'Institución', incidencias: 9, incidenciasAnterior: 16, variacionAbsoluta: -7, variacionPorcentual: -43.75, negativas: 8, negativasAnterior: 13, puntos: 11.75, puntosAnterior: 19.0, variacionPuntos: -7.25, variacionPuntosPorcentual: -38.16, estudiantesAfectados: 5, estudiantesAfectadosAnterior: 6}], exactas: ['grupo', 'grupoNombre', 'incidencias', 'incidenciasAnterior', 'variacionAbsoluta', 'negativas', 'negativasAnterior', 'estudiantesAfectados', 'estudiantesAfectadosAnterior'], aprox: ['variacionPorcentual', 'puntos', 'puntosAnterior', 'variacionPuntos', 'variacionPuntosPorcentual'], aprox4: [], conjuntos: [], listas: []},
  {orden: 99, caso: 'variacion_fechas_jornada · incidencias_variacion', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-03-17', hasta: '2025-03-23', nivel: 'JORNADA'}, esperadas: [{k: '2', grupo: '2', grupoNombre: 'Vespertina', incidencias: 2, incidenciasAnterior: 1, variacionAbsoluta: 1, variacionPorcentual: 100.0, negativas: 1, negativasAnterior: 1, puntos: 4.25, puntosAnterior: 0.25, variacionPuntos: 4.0, variacionPuntosPorcentual: 1600.0, estudiantesAfectados: 2, estudiantesAfectadosAnterior: 1}, {k: '1', grupo: '1', grupoNombre: 'Matutina', incidencias: 2, incidenciasAnterior: 2, variacionAbsoluta: 0, variacionPorcentual: 0.0, negativas: 2, negativasAnterior: 2, puntos: 4.5, puntosAnterior: 1.5, variacionPuntos: 3.0, variacionPuntosPorcentual: 200.0, estudiantesAfectados: 2, estudiantesAfectadosAnterior: 2}], exactas: ['grupo', 'grupoNombre', 'incidencias', 'incidenciasAnterior', 'variacionAbsoluta', 'negativas', 'negativasAnterior', 'estudiantesAfectados', 'estudiantesAfectadosAnterior'], aprox: ['variacionPorcentual', 'puntos', 'puntosAnterior', 'variacionPuntos', 'variacionPuntosPorcentual'], aprox4: [], conjuntos: [], listas: []},
  {orden: 100, caso: 'variacion_bimestre_resta_grado · incidencias_variacion', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 5, nivel: 'GRADO', movimiento: 'RESTA'}, esperadas: [{k: 'PRI-2', grupo: 'PRI-2', grupoNombre: '2do Primaria', incidencias: 1, incidenciasAnterior: 0, variacionAbsoluta: 1, variacionPorcentual: null, negativas: 1, negativasAnterior: 0, puntos: 3.0, puntosAnterior: 0.0, variacionPuntos: 3.0, variacionPuntosPorcentual: null, estudiantesAfectados: 1, estudiantesAfectadosAnterior: 0}, {k: 'BAS-2', grupo: 'BAS-2', grupoNombre: '2do Básico', incidencias: 1, incidenciasAnterior: 0, variacionAbsoluta: 1, variacionPorcentual: null, negativas: 1, negativasAnterior: 0, puntos: 1.5, puntosAnterior: 0.0, variacionPuntos: 1.5, variacionPuntosPorcentual: null, estudiantesAfectados: 1, estudiantesAfectadosAnterior: 0}, {k: 'PRI-1', grupo: 'PRI-1', grupoNombre: '1ro Primaria', incidencias: 0, incidenciasAnterior: 2, variacionAbsoluta: -2, variacionPorcentual: -100.0, negativas: 0, negativasAnterior: 2, puntos: 0.0, puntosAnterior: 1.25, variacionPuntos: -1.25, variacionPuntosPorcentual: -100.0, estudiantesAfectados: 0, estudiantesAfectadosAnterior: 1}], exactas: ['grupo', 'grupoNombre', 'incidencias', 'incidenciasAnterior', 'variacionAbsoluta', 'negativas', 'negativasAnterior', 'estudiantesAfectados', 'estudiantesAfectadosAnterior'], aprox: ['variacionPorcentual', 'puntos', 'puntosAnterior', 'variacionPuntos', 'variacionPuntosPorcentual'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH *, CASE WHEN idPeriodo IS NOT NULL THEN 'BIMESTRE'
                WHEN p.anio IS NOT NULL AND p.desde IS NULL AND p.hasta IS NULL THEN 'ANIO'
                ELSE 'FECHAS' END AS modo
    OPTIONAL MATCH (bAnt:Bimestre)-[:SIGUIENTE]->(:Bimestre {idPeriodo: idPeriodo})
    WITH *,
         CASE modo
           WHEN 'BIMESTRE' THEN {idPeriodo: coalesce(bAnt.idPeriodo, -1), desde: null, hasta: null}
           WHEN 'ANIO' THEN {idPeriodo: null,
                              desde: date({year: toInteger(p.anio) - 1, month: 1, day: 1}),
                              hasta: date({year: toInteger(p.anio) - 1, month: 12, day: 31})}
           ELSE CASE WHEN desde IS NULL OR hasta IS NULL THEN {idPeriodo: -1, desde: null, hasta: null}
                     ELSE {idPeriodo: null,
                           desde: desde - duration({days: duration.inDays(desde, hasta).days + 1}),
                           hasta: desde - duration({days: 1})} END
         END AS anterior
    UNWIND [{tipo: 'ACTUAL', idPeriodo: idPeriodo, desde: desde, hasta: hasta},
            {tipo: 'ANTERIOR', idPeriodo: anterior.idPeriodo, desde: anterior.desde, hasta: anterior.hasta}] AS v
    CALL (p, v, nivel, movimiento) {
      MATCH (inc:Incidencia {estado: 'APROBADA'})-[:EN_DIA]->(dj:DiaJornada)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE (v.desde IS NULL OR dj.fecha >= v.desde)
        AND (v.hasta IS NULL OR dj.fecha <= v.hasta)
        AND (v.idPeriodo IS NULL OR b.idPeriodo = v.idPeriodo)
        AND (movimiento IS NULL OR inc.movimiento = movimiento)
      MATCH (inc)-[:EN_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
            (s)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico),
            (i)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      WITH inc, e,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      RETURN grupo, grupoNombre,
             count(inc) AS incidencias,
             count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS negativas,
             sum(inc.puntos) AS puntos,
             count(DISTINCT e) AS afectados
    }
    WITH grupo, grupoNombre,
         sum(CASE WHEN v.tipo = 'ACTUAL' THEN incidencias ELSE 0 END) AS actual,
         sum(CASE WHEN v.tipo = 'ANTERIOR' THEN incidencias ELSE 0 END) AS anteriorN,
         sum(CASE WHEN v.tipo = 'ACTUAL' THEN negativas ELSE 0 END) AS negativasActual,
         sum(CASE WHEN v.tipo = 'ANTERIOR' THEN negativas ELSE 0 END) AS negativasAnterior,
         sum(CASE WHEN v.tipo = 'ACTUAL' THEN puntos ELSE 0.0 END) AS puntosActual,
         sum(CASE WHEN v.tipo = 'ANTERIOR' THEN puntos ELSE 0.0 END) AS puntosAnterior,
         sum(CASE WHEN v.tipo = 'ACTUAL' THEN afectados ELSE 0 END) AS afectadosActual,
         sum(CASE WHEN v.tipo = 'ANTERIOR' THEN afectados ELSE 0 END) AS afectadosAnterior
    RETURN grupo, grupoNombre,
           actual AS incidencias, anteriorN AS incidenciasAnterior,
           actual - anteriorN AS variacionAbsoluta,
           CASE WHEN anteriorN > 0 THEN round(100.0 * (actual - anteriorN) / anteriorN, 2) END AS variacionPorcentual,
           negativasActual AS negativas, negativasAnterior,
           round(puntosActual, 2) AS puntos, round(puntosAnterior, 2) AS puntosAnterior,
           round(puntosActual - puntosAnterior, 2) AS variacionPuntos,
           CASE WHEN puntosAnterior > 0 THEN round(100.0 * (puntosActual - puntosAnterior) / puntosAnterior, 2) END AS variacionPuntosPorcentual,
           afectadosActual AS estudiantesAfectados, afectadosAnterior AS estudiantesAfectadosAnterior
    ORDER BY grupoNombre, grupo
  }
  RETURN collect({k: coalesce(toString(grupo), 'null'), grupo: grupo, grupoNombre: grupoNombre, incidencias: incidencias, incidenciasAnterior: incidenciasAnterior, variacionAbsoluta: variacionAbsoluta, variacionPorcentual: variacionPorcentual, negativas: negativas, negativasAnterior: negativasAnterior, puntos: puntos, puntosAnterior: puntosAnterior, variacionPuntos: variacionPuntos, variacionPuntosPorcentual: variacionPuntosPorcentual, estudiantesAfectados: estudiantesAfectados, estudiantesAfectadosAnterior: estudiantesAfectadosAnterior}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · punteo_actitudinal · 10 casos
//   punteo_bimestre_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 2, "nivel": "SECCION"}
//   punteo_bimestre_entre_anios: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 5, "nivel": "ESTUDIANTE"}
//   punteo_bimestre_sin_filas: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 3, "nivel": "ESTUDIANTE"}
//   punteo_bimestre_anterior_sin_filas: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "idPeriodo": 4, "nivel": "ESTUDIANTE"}
//   punteo_anual_institucion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   punteo_anual_estudiante: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "ESTUDIANTE"}
//   punteo_anual_2026_nivel: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "nivel": "NIVEL"}
//   punteo_fechas_estudiante: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-03-10", "hasta": "2025-03-20", "nivel": "ESTUDIANTE"}
//   punteo_fechas_2026_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2026-09-14", "hasta": "2026-09-30", "nivel": "SECCION"}
//   punteo_fechas_inicio_de_anio: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2026-09-01", "hasta": "2026-09-30", "nivel": "JORNADA"}

UNWIND [
  {orden: 101, caso: 'punteo_bimestre_seccion · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 2, nivel: 'SECCION'}, esperadas: [{k: '1', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', estudiantes: 3, punteoActual: 9.5, punteoAnterior: 9.5, estudiantesConAnterior: 3, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 9.0, punteoMaximo: 10.0}, {k: '2', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', estudiantes: 2, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 2, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '3', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', estudiantes: 3, punteoActual: 10.0, punteoAnterior: 8.5, estudiantesConAnterior: 2, variacionAbsoluta: 1.5, variacionPorcentual: 17.65, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '4', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 9.75, estudiantesConAnterior: 1, variacionAbsoluta: 0.25, variacionPorcentual: 2.56, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConAnterior'], aprox: ['punteoActual', 'punteoAnterior', 'variacionAbsoluta', 'variacionPorcentual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 102, caso: 'punteo_bimestre_entre_anios · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 5, nivel: 'ESTUDIANTE'}, esperadas: [{k: '1', grupo: '1', grupoNombre: 'Ana López (E-01)', estudiantes: 1, punteoActual: 7.0, punteoAnterior: 9.25, estudiantesConAnterior: 1, variacionAbsoluta: -2.25, variacionPorcentual: -24.32, punteoMinimo: 7.0, punteoMaximo: 7.0}, {k: '2', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '3', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '4', grupo: '4', grupoNombre: 'Diego Soto (E-04)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '6', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '7', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', estudiantes: 1, punteoActual: 8.5, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: -1.5, variacionPorcentual: -15.0, punteoMinimo: 8.5, punteoMaximo: 8.5}, {k: '8', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '9', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConAnterior'], aprox: ['punteoActual', 'punteoAnterior', 'variacionAbsoluta', 'variacionPorcentual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 103, caso: 'punteo_bimestre_sin_filas · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 3, nivel: 'ESTUDIANTE'}, esperadas: [{k: '1', grupo: '1', grupoNombre: 'Ana López (E-01)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '2', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', estudiantes: 1, punteoActual: 7.0, punteoAnterior: 9.5, estudiantesConAnterior: 1, variacionAbsoluta: -2.5, variacionPorcentual: -26.32, punteoMinimo: 7.0, punteoMaximo: 7.0}, {k: '4', grupo: '4', grupoNombre: 'Diego Soto (E-04)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '5', grupo: '5', grupoNombre: 'Elena Pérez (E-05)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '6', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '7', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', estudiantes: 1, punteoActual: 6.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: -4.0, variacionPorcentual: -40.0, punteoMinimo: 6.0, punteoMaximo: 6.0}, {k: '9', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '8', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '3', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', estudiantes: 1, punteoActual: 8.5, punteoAnterior: 9.0, estudiantesConAnterior: 1, variacionAbsoluta: -0.5, variacionPorcentual: -5.56, punteoMinimo: 8.5, punteoMaximo: 8.5}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConAnterior'], aprox: ['punteoActual', 'punteoAnterior', 'variacionAbsoluta', 'variacionPorcentual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 104, caso: 'punteo_bimestre_anterior_sin_filas · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', idPeriodo: 4, nivel: 'ESTUDIANTE'}, esperadas: [{k: '1', grupo: '1', grupoNombre: 'Ana López (E-01)', estudiantes: 1, punteoActual: 9.25, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: -0.75, variacionPorcentual: -7.5, punteoMinimo: 9.25, punteoMaximo: 9.25}, {k: '2', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 7.0, estudiantesConAnterior: 1, variacionAbsoluta: 3.0, variacionPorcentual: 42.86, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '5', grupo: '5', grupoNombre: 'Elena Pérez (E-05)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '6', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '7', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 6.0, estudiantesConAnterior: 1, variacionAbsoluta: 4.0, variacionPorcentual: 66.67, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '9', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '8', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '3', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 8.5, estudiantesConAnterior: 1, variacionAbsoluta: 1.5, variacionPorcentual: 17.65, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConAnterior'], aprox: ['punteoActual', 'punteoAnterior', 'variacionAbsoluta', 'variacionPorcentual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 105, caso: 'punteo_anual_institucion · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: 'INSTITUCION', grupo: 'INSTITUCION', grupoNombre: 'Institución', estudiantes: 9, punteoActual: 9.57, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 8.25, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'punteoAnterior', 'estudiantesConAnterior', 'variacionAbsoluta', 'variacionPorcentual'], aprox: ['punteoActual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 106, caso: 'punteo_anual_estudiante · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'ESTUDIANTE'}, esperadas: [{k: '1', grupo: '1', grupoNombre: 'Ana López (E-01)', estudiantes: 1, punteoActual: 9.81, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 9.81, punteoMaximo: 9.81}, {k: '2', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', estudiantes: 1, punteoActual: 8.88, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 8.88, punteoMaximo: 8.88}, {k: '3', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', estudiantes: 1, punteoActual: 9.25, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 9.25, punteoMaximo: 9.25}, {k: '4', grupo: '4', grupoNombre: 'Diego Soto (E-04)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '5', grupo: '5', grupoNombre: 'Elena Pérez (E-05)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '6', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '7', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', estudiantes: 1, punteoActual: 8.25, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 8.25, punteoMaximo: 8.25}, {k: '9', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', estudiantes: 1, punteoActual: 9.94, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 9.94, punteoMaximo: 9.94}, {k: '8', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'punteoAnterior', 'estudiantesConAnterior', 'variacionAbsoluta', 'variacionPorcentual'], aprox: ['punteoActual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 107, caso: 'punteo_anual_2026_nivel · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, nivel: 'NIVEL'}, esperadas: [{k: 'PRI', grupo: 'PRI', grupoNombre: 'Primaria', estudiantes: 5, punteoActual: 9.68, punteoAnterior: 9.48, estudiantesConAnterior: 4, variacionAbsoluta: 0.3, variacionPorcentual: 3.13, punteoMinimo: 9.25, punteoMaximo: 10.0}, {k: 'BAS', grupo: 'BAS', grupoNombre: 'Básico', estudiantes: 3, punteoActual: 9.67, punteoAnterior: 9.42, estudiantesConAnterior: 3, variacionAbsoluta: 0.25, variacionPorcentual: 2.65, punteoMinimo: 9.13, punteoMaximo: 10.0}, {k: 'DIV', grupo: 'DIV', grupoNombre: 'Diversificado', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 9.94, estudiantesConAnterior: 1, variacionAbsoluta: 0.06, variacionPorcentual: 0.63, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConAnterior'], aprox: ['punteoActual', 'punteoAnterior', 'variacionAbsoluta', 'variacionPorcentual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 108, caso: 'punteo_fechas_estudiante · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-03-10', hasta: '2025-03-20', nivel: 'ESTUDIANTE'}, esperadas: [{k: '1', grupo: '1', grupoNombre: 'Ana López (E-01)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '2', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', estudiantes: 1, punteoActual: 7.0, punteoAnterior: 9.0, estudiantesConAnterior: 1, variacionAbsoluta: -2.0, variacionPorcentual: -22.22, punteoMinimo: 7.0, punteoMaximo: 7.0}, {k: '3', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', estudiantes: 1, punteoActual: 8.5, punteoAnterior: 9.5, estudiantesConAnterior: 1, variacionAbsoluta: -1.0, variacionPorcentual: -10.53, punteoMinimo: 8.5, punteoMaximo: 8.5}, {k: '4', grupo: '4', grupoNombre: 'Diego Soto (E-04)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '5', grupo: '5', grupoNombre: 'Elena Pérez (E-05)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '6', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '7', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', estudiantes: 1, punteoActual: 6.0, punteoAnterior: 7.0, estudiantesConAnterior: 1, variacionAbsoluta: -1.0, variacionPorcentual: -14.29, punteoMinimo: 6.0, punteoMaximo: 6.0}, {k: '9', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 9.75, estudiantesConAnterior: 1, variacionAbsoluta: 0.25, variacionPorcentual: 2.56, punteoMinimo: 10.0, punteoMaximo: 10.0}, {k: '8', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', estudiantes: 1, punteoActual: 10.0, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConAnterior'], aprox: ['punteoActual', 'punteoAnterior', 'variacionAbsoluta', 'variacionPorcentual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 109, caso: 'punteo_fechas_2026_seccion · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2026-09-14', hasta: '2026-09-30', nivel: 'SECCION'}, esperadas: [{k: '5', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', estudiantes: 5, punteoActual: 9.55, punteoAnterior: 9.25, estudiantesConAnterior: 4, variacionAbsoluta: 0.75, variacionPorcentual: 8.11, punteoMinimo: 7.75, punteoMaximo: 10.0}, {k: '6', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', estudiantes: 3, punteoActual: 9.83, punteoAnterior: 9.5, estudiantesConAnterior: 3, variacionAbsoluta: 0.33, variacionPorcentual: 3.51, punteoMinimo: 9.5, punteoMaximo: 10.0}, {k: '7', grupo: '7', grupoNombre: '5to Diversificado - Perito Contador, Sección A (2026) · Sabado', estudiantes: 1, punteoActual: 10.0, punteoAnterior: 10.0, estudiantesConAnterior: 1, variacionAbsoluta: 0.0, variacionPorcentual: 0.0, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConAnterior'], aprox: ['punteoActual', 'punteoAnterior', 'variacionAbsoluta', 'variacionPorcentual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 110, caso: 'punteo_fechas_inicio_de_anio · punteo_actitudinal', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2026-09-01', hasta: '2026-09-30', nivel: 'JORNADA'}, esperadas: [{k: '1', grupo: '1', grupoNombre: 'Matutina', estudiantes: 5, punteoActual: 9.55, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 7.75, punteoMaximo: 10.0}, {k: '2', grupo: '2', grupoNombre: 'Vespertina', estudiantes: 3, punteoActual: 9.83, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 9.5, punteoMaximo: 10.0}, {k: '3', grupo: '3', grupoNombre: 'Sabado', estudiantes: 1, punteoActual: 10.0, punteoAnterior: null, estudiantesConAnterior: 0, variacionAbsoluta: null, variacionPorcentual: null, punteoMinimo: 10.0, punteoMaximo: 10.0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'punteoAnterior', 'estudiantesConAnterior', 'variacionAbsoluta', 'variacionPorcentual'], aprox: ['punteoActual', 'punteoMinimo', 'punteoMaximo'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      WITH e, dj, b,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e, max(dj.fecha) AS ultimoDia, collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           collect(DISTINCT b) AS bimestres
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, bimestres, ultimoDia
    }
    WITH *, CASE WHEN idPeriodo IS NOT NULL THEN 'BIMESTRE'
                WHEN p.anio IS NOT NULL AND p.desde IS NULL AND p.hasta IS NULL THEN 'ANIO'
                ELSE 'FECHAS' END AS modo,
         CASE WHEN desde IS NULL THEN null ELSE desde - duration({days: 1}) END AS previo
    CALL (e, p, modo, idPeriodo, bimestres, ultimoDia, previo) {
      // Bimestral
      WITH e, modo, idPeriodo
      WHERE modo = 'BIMESTRE'
      MATCH (b:Bimestre {idPeriodo: idPeriodo})
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(act:Actitudinal)-[:DEL_BIMESTRE]->(b)
      OPTIONAL MATCH (bAnt:Bimestre)-[:SIGUIENTE]->(b)
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(actAnt:Actitudinal)-[:DEL_BIMESTRE]->(bAnt)
      RETURN coalesce(act.punteoActual, 10.0) AS punteo,
             CASE WHEN bAnt IS NOT NULL AND EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bAnt)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
                  THEN coalesce(actAnt.punteoActual, 10.0) END AS anterior
      UNION ALL
      // Anual
      WITH e, p, modo, bimestres
      WHERE modo = 'ANIO'
      CALL (e, bimestres) {
        UNWIND bimestres AS bx
        OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
        RETURN avg(coalesce(ax.punteoActual, 10.0)) AS punteoAnio
      }
      CALL (e, p) {
        OPTIONAL MATCH (bx:Bimestre {anio: toInteger(p.anio) - 1})
        WHERE EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bx)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
        OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
        RETURN avg(CASE WHEN bx IS NOT NULL THEN coalesce(ax.punteoActual, 10.0) END) AS punteoAnioAnterior
      }
      RETURN punteoAnio AS punteo, punteoAnioAnterior AS anterior
      UNION ALL
      // Por fechas
      WITH e, modo, ultimoDia, previo
      WHERE modo = 'FECHAS'
      CALL (e, ultimoDia) {
        OPTIONAL MATCH (e)-[:TIENE_INSCRIPCION]->(iv:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(jv:Jornada)
        WHERE iv.fechaInicio <= ultimoDia AND iv.fechaFinEfectiva >= ultimoDia
        WITH e, ultimoDia, jv ORDER BY iv.fechaInicio DESC LIMIT 1
        OPTIONAL MATCH (:DiaJornada {clave: toString(jv.idJornada) + '|' + toString(ultimoDia)})-[:EN_BIMESTRE]->(bv:Bimestre)
        OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(av:Actitudinal)-[:DEL_BIMESTRE]->(bv)
        OPTIONAL MATCH (av)-[:INCLUYE]->(iv2:Incidencia)
        WHERE iv2.estado = 'APROBADA' AND iv2.fecha <= ultimoDia
        WITH bv, 10.0 + sum(coalesce(iv2.delta, 0.0)) AS bruto
        RETURN CASE WHEN bv IS NULL THEN null
                    WHEN bruto > 10 THEN 10.0
                    WHEN bruto < 0 THEN 0.0
                    ELSE bruto END AS punteoCorte
      }
      CALL (e, previo) {
        OPTIONAL MATCH (e)-[:TIENE_INSCRIPCION]->(iv:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(jv:Jornada)
        WHERE iv.fechaInicio <= previo AND iv.fechaFinEfectiva >= previo
        WITH e, previo, jv ORDER BY iv.fechaInicio DESC LIMIT 1
        OPTIONAL MATCH (:DiaJornada {clave: toString(jv.idJornada) + '|' + toString(previo)})-[:EN_BIMESTRE]->(bv:Bimestre)
        OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(av:Actitudinal)-[:DEL_BIMESTRE]->(bv)
        OPTIONAL MATCH (av)-[:INCLUYE]->(iv2:Incidencia)
        WHERE iv2.estado = 'APROBADA' AND iv2.fecha <= previo
        WITH bv, 10.0 + sum(coalesce(iv2.delta, 0.0)) AS bruto
        RETURN CASE WHEN bv IS NULL THEN null
                    WHEN bruto > 10 THEN 10.0
                    WHEN bruto < 0 THEN 0.0
                    ELSE bruto END AS punteoPrevio
      }
      RETURN punteoCorte AS punteo, punteoPrevio AS anterior
    }
    RETURN grupo, grupoNombre,
           count(e) AS estudiantes,
           round(avg(punteo), 2) AS punteoActual,
           round(avg(anterior), 2) AS punteoAnterior,
           count(anterior) AS estudiantesConAnterior,
           round(avg(CASE WHEN anterior IS NOT NULL THEN punteo - anterior END), 2) AS variacionAbsoluta,
           CASE WHEN sum(CASE WHEN anterior > 0 THEN anterior ELSE 0.0 END) > 0
                THEN round(100.0 * sum(CASE WHEN anterior > 0 THEN punteo - anterior ELSE 0.0 END)
                           / sum(CASE WHEN anterior > 0 THEN anterior ELSE 0.0 END), 2) END AS variacionPorcentual,
           round(min(punteo), 2) AS punteoMinimo,
           round(max(punteo), 2) AS punteoMaximo
    ORDER BY grupoNombre, grupo
  }
  RETURN collect({k: coalesce(toString(grupo), 'null'), grupo: grupo, grupoNombre: grupoNombre, estudiantes: estudiantes, punteoActual: punteoActual, punteoAnterior: punteoAnterior, estudiantesConAnterior: estudiantesConAnterior, variacionAbsoluta: variacionAbsoluta, variacionPorcentual: variacionPorcentual, punteoMinimo: punteoMinimo, punteoMaximo: punteoMaximo}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · dias_sin_incidencias · 3 casos
//   racha_2025_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "SECCION"}
//   racha_2026_estudiante: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "nivel": "ESTUDIANTE"}
//   racha_2025_resta_institucion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "movimiento": "RESTA"}

UNWIND [
  {orden: 111, caso: 'racha_2025_seccion · dias_sin_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'SECCION'}, esperadas: [{k: '1', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', estudiantes: 2, estudiantesConIncidencias: 2, ultimaIncidencia: '2025-03-25', diasSinIncidenciasGrupo: 3, promedioDiasSinIncidenciasPorEstudiante: 5.0, minimoDiasSinIncidencias: 3}, {k: '2', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', estudiantes: 3, estudiantesConIncidencias: 1, ultimaIncidencia: '2025-03-19', diasSinIncidenciasGrupo: 6, promedioDiasSinIncidenciasPorEstudiante: 12.0, minimoDiasSinIncidencias: 6}, {k: '3', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', estudiantes: 3, estudiantesConIncidencias: 2, ultimaIncidencia: '2025-03-20', diasSinIncidenciasGrupo: 6, promedioDiasSinIncidenciasPorEstudiante: 11.33, minimoDiasSinIncidencias: 6}, {k: '4', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', estudiantes: 1, estudiantesConIncidencias: 1, ultimaIncidencia: '2025-03-08', diasSinIncidenciasGrupo: 3, promedioDiasSinIncidenciasPorEstudiante: 3.0, minimoDiasSinIncidencias: 3}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConIncidencias', 'ultimaIncidencia', 'diasSinIncidenciasGrupo', 'minimoDiasSinIncidencias'], aprox: ['promedioDiasSinIncidenciasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 112, caso: 'racha_2026_estudiante · dias_sin_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, nivel: 'ESTUDIANTE'}, esperadas: [{k: '1', grupo: '1', grupoNombre: 'Ana López (E-01)', estudiantes: 1, estudiantesConIncidencias: 1, ultimaIncidencia: '2026-09-18', diasSinIncidenciasGrupo: 8, promedioDiasSinIncidenciasPorEstudiante: 8.0, minimoDiasSinIncidencias: 8}, {k: '2', grupo: '2', grupoNombre: 'Bruno Méndez (E-02)', estudiantes: 1, estudiantesConIncidencias: 1, ultimaIncidencia: '2026-09-22', diasSinIncidenciasGrupo: 6, promedioDiasSinIncidenciasPorEstudiante: 6.0, minimoDiasSinIncidencias: 6}, {k: '3', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', estudiantes: 1, estudiantesConIncidencias: 0, ultimaIncidencia: null, diasSinIncidenciasGrupo: 17, promedioDiasSinIncidenciasPorEstudiante: 17.0, minimoDiasSinIncidencias: 17}, {k: '4', grupo: '4', grupoNombre: 'Diego Soto (E-04)', estudiantes: 1, estudiantesConIncidencias: 0, ultimaIncidencia: null, diasSinIncidenciasGrupo: 17, promedioDiasSinIncidenciasPorEstudiante: 17.0, minimoDiasSinIncidencias: 17}, {k: '6', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', estudiantes: 1, estudiantesConIncidencias: 1, ultimaIncidencia: '2026-09-29', diasSinIncidenciasGrupo: 1, promedioDiasSinIncidenciasPorEstudiante: 1.0, minimoDiasSinIncidencias: 1}, {k: '7', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', estudiantes: 1, estudiantesConIncidencias: 1, ultimaIncidencia: '2026-09-24', diasSinIncidenciasGrupo: 4, promedioDiasSinIncidenciasPorEstudiante: 4.0, minimoDiasSinIncidencias: 4}, {k: '8', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', estudiantes: 1, estudiantesConIncidencias: 0, ultimaIncidencia: null, diasSinIncidenciasGrupo: 17, promedioDiasSinIncidenciasPorEstudiante: 17.0, minimoDiasSinIncidencias: 17}, {k: '9', grupo: '9', grupoNombre: 'Iris Morales Ruiz (E-09)', estudiantes: 1, estudiantesConIncidencias: 0, ultimaIncidencia: null, diasSinIncidenciasGrupo: 4, promedioDiasSinIncidenciasPorEstudiante: 4.0, minimoDiasSinIncidencias: 4}, {k: '10', grupo: '10', grupoNombre: 'Jorge Vega (E-10)', estudiantes: 1, estudiantesConIncidencias: 1, ultimaIncidencia: '2026-09-30', diasSinIncidenciasGrupo: 0, promedioDiasSinIncidenciasPorEstudiante: 0.0, minimoDiasSinIncidencias: 0}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConIncidencias', 'ultimaIncidencia', 'diasSinIncidenciasGrupo', 'minimoDiasSinIncidencias'], aprox: ['promedioDiasSinIncidenciasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 113, caso: 'racha_2025_resta_institucion · dias_sin_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, movimiento: 'RESTA'}, esperadas: [{k: 'INSTITUCION', grupo: 'INSTITUCION', grupoNombre: 'Institución', estudiantes: 9, estudiantesConIncidencias: 6, ultimaIncidencia: '2025-03-24', diasSinIncidenciasGrupo: 6, promedioDiasSinIncidenciasPorEstudiante: 9.44, minimoDiasSinIncidencias: 3}], exactas: ['grupo', 'grupoNombre', 'estudiantes', 'estudiantesConIncidencias', 'ultimaIncidencia', 'diasSinIncidenciasGrupo', 'minimoDiasSinIncidencias'], aprox: ['promedioDiasSinIncidenciasPorEstudiante'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      WITH e, dj,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e, max(dj.fecha) AS corte, collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias
      WITH *, [x IN dias WHERE x.f = corte][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, corte
    }
    CALL (e, corte, movimiento) {
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(:Actitudinal)-[:INCLUYE]->(inc:Incidencia)
      WHERE inc.estado = 'APROBADA' AND inc.fecha <= corte AND inc.fecha.year = corte.year
        AND (movimiento IS NULL OR inc.movimiento = movimiento)
      RETURN max(inc.fecha) AS ultimaIncidencia
    }
    CALL (e, corte, ultimaIncidencia) {
      OPTIONAL MATCH (e)-[:TIENE_INSCRIPCION]->(ix:Inscripcion)-[:EN_SECCION]->(sx:Seccion)-[:EN_JORNADA]->(jx:Jornada)
      WHERE sx.anio = corte.year
      OPTIONAL MATCH (dx:DiaAcademico)
      WHERE dx.idJornada = jx.idJornada
        AND dx.fecha >= ix.fechaInicio AND dx.fecha <= ix.fechaFinEfectiva
        AND dx.fecha <= corte
        AND (ultimaIncidencia IS NULL OR dx.fecha > ultimaIncidencia)
      RETURN count(dx) AS diasSinIncidencias, collect(dx.fecha) AS fechasSinIncidencias
    }
    WITH grupo, grupoNombre,
         count(e) AS estudiantes,
         count(ultimaIncidencia) AS estudiantesConIncidencias,
         max(ultimaIncidencia) AS ultimaIncidenciaGrupo,
         avg(diasSinIncidencias) AS promedio,
         min(diasSinIncidencias) AS minimo,
         collect(fechasSinIncidencias) AS listas
    CALL (listas, ultimaIncidenciaGrupo) {
      UNWIND listas AS lista
      UNWIND lista AS d
      WITH d, ultimaIncidenciaGrupo
      WHERE ultimaIncidenciaGrupo IS NULL OR d > ultimaIncidenciaGrupo
      RETURN count(DISTINCT d) AS diasGrupo
    }
    RETURN grupo, grupoNombre, estudiantes, estudiantesConIncidencias,
           toString(ultimaIncidenciaGrupo) AS ultimaIncidencia,
           diasGrupo AS diasSinIncidenciasGrupo,
           round(promedio, 2) AS promedioDiasSinIncidenciasPorEstudiante,
           minimo AS minimoDiasSinIncidencias
    ORDER BY grupoNombre, grupo
  }
  RETURN collect({k: coalesce(toString(grupo), 'null'), grupo: grupo, grupoNombre: grupoNombre, estudiantes: estudiantes, estudiantesConIncidencias: estudiantesConIncidencias, ultimaIncidencia: ultimaIncidencia, diasSinIncidenciasGrupo: diasSinIncidenciasGrupo, promedioDiasSinIncidenciasPorEstudiante: promedioDiasSinIncidenciasPorEstudiante, minimoDiasSinIncidencias: minimoDiasSinIncidencias}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · distribucion_estudiantes_incidencias · 3 casos
//   distribucion_2025_institucion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   distribucion_2025_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "nivel": "SECCION"}
//   distribucion_2026_resta: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "movimiento": "RESTA", "nivel": "JORNADA"}

UNWIND [
  {orden: 114, caso: 'distribucion_2025_institucion · distribucion_estudiantes_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: 'INSTITUCION|0', grupo: 'INSTITUCION', grupoNombre: 'Institución', cantidadIncidencias: '0', estudiantes: 3, porcentaje: 33.33}, {k: 'INSTITUCION|1', grupo: 'INSTITUCION', grupoNombre: 'Institución', cantidadIncidencias: '1', estudiantes: 1, porcentaje: 11.11}, {k: 'INSTITUCION|2', grupo: 'INSTITUCION', grupoNombre: 'Institución', cantidadIncidencias: '2', estudiantes: 1, porcentaje: 11.11}, {k: 'INSTITUCION|3', grupo: 'INSTITUCION', grupoNombre: 'Institución', cantidadIncidencias: '3', estudiantes: 3, porcentaje: 33.33}, {k: 'INSTITUCION|4', grupo: 'INSTITUCION', grupoNombre: 'Institución', cantidadIncidencias: '4', estudiantes: 1, porcentaje: 11.11}], exactas: ['grupo', 'grupoNombre', 'cantidadIncidencias', 'estudiantes'], aprox: ['porcentaje'], aprox4: [], conjuntos: [], listas: []},
  {orden: 115, caso: 'distribucion_2025_seccion · distribucion_estudiantes_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, nivel: 'SECCION'}, esperadas: [{k: '1|2', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', cantidadIncidencias: '2', estudiantes: 1, porcentaje: 33.33}, {k: '1|3', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', cantidadIncidencias: '3', estudiantes: 1, porcentaje: 33.33}, {k: '1|4', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', cantidadIncidencias: '4', estudiantes: 1, porcentaje: 33.33}, {k: '2|0', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', cantidadIncidencias: '0', estudiantes: 2, porcentaje: 66.67}, {k: '2|1', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', cantidadIncidencias: '1', estudiantes: 1, porcentaje: 33.33}, {k: '3|0', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', cantidadIncidencias: '0', estudiantes: 1, porcentaje: 33.33}, {k: '3|2', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', cantidadIncidencias: '2', estudiantes: 1, porcentaje: 33.33}, {k: '3|3', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', cantidadIncidencias: '3', estudiantes: 1, porcentaje: 33.33}, {k: '4|1', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', cantidadIncidencias: '1', estudiantes: 1, porcentaje: 100.0}], exactas: ['grupo', 'grupoNombre', 'cantidadIncidencias', 'estudiantes'], aprox: ['porcentaje'], aprox4: [], conjuntos: [], listas: []},
  {orden: 116, caso: 'distribucion_2026_resta · distribucion_estudiantes_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, movimiento: 'RESTA', nivel: 'JORNADA'}, esperadas: [{k: '1|0', grupo: '1', grupoNombre: 'Matutina', cantidadIncidencias: '0', estudiantes: 2, porcentaje: 40.0}, {k: '1|1', grupo: '1', grupoNombre: 'Matutina', cantidadIncidencias: '1', estudiantes: 1, porcentaje: 20.0}, {k: '1|2', grupo: '1', grupoNombre: 'Matutina', cantidadIncidencias: '2', estudiantes: 2, porcentaje: 40.0}, {k: '2|0', grupo: '2', grupoNombre: 'Vespertina', cantidadIncidencias: '0', estudiantes: 1, porcentaje: 33.33}, {k: '2|1', grupo: '2', grupoNombre: 'Vespertina', cantidadIncidencias: '1', estudiantes: 1, porcentaje: 33.33}, {k: '2|2', grupo: '2', grupoNombre: 'Vespertina', cantidadIncidencias: '2', estudiantes: 1, porcentaje: 33.33}, {k: '3|0', grupo: '3', grupoNombre: 'Sabado', cantidadIncidencias: '0', estudiantes: 1, porcentaje: 100.0}], exactas: ['grupo', 'grupoNombre', 'cantidadIncidencias', 'estudiantes'], aprox: ['porcentaje'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      WITH e, i,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      RETURN grupo, grupoNombre, e, collect(DISTINCT i) AS inscripciones
    }
    CALL (inscripciones, desde, hasta, idPeriodo, movimiento) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia)-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE inc.estado = 'APROBADA'
        AND (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
        AND (movimiento IS NULL OR inc.movimiento = movimiento)
      RETURN count(inc) AS cantidad
    }
    WITH grupo, grupoNombre, CASE WHEN cantidad >= 5 THEN '5+' ELSE toString(cantidad) END AS rango, count(*) AS estudiantes
    WITH grupo, grupoNombre, collect({rango: rango, estudiantes: estudiantes}) AS filas, sum(estudiantes) AS total
    UNWIND filas AS f
    RETURN grupo, grupoNombre, f.rango AS cantidadIncidencias, f.estudiantes AS estudiantes,
           round(100.0 * f.estudiantes / total, 2) AS porcentaje
    ORDER BY grupoNombre, grupo, cantidadIncidencias
  }
  RETURN collect({k: coalesce(toString(grupo), 'null') + '|' + coalesce(toString(cantidadIncidencias), 'null'), grupo: grupo, grupoNombre: grupoNombre, cantidadIncidencias: cantidadIncidencias, estudiantes: estudiantes, porcentaje: porcentaje}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · relacion_por_estudiante · 2 casos
//   relacion_estudiantes_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   relacion_estudiantes_2026_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "nivel": "SECCION"}

UNWIND [
  {orden: 117, caso: 'relacion_estudiantes_2025 · relacion_por_estudiante', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '1', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 18, presentes: 18, tardanzas: 0, ausencias: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, incidencias: 3, negativas: 2, positivas: 1, graves: 0, moderadas: 0, menores: 2, punteo: 9.81, variacionPunteo: -0.75}, {k: '2', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 18, presentes: 14, tardanzas: 4, ausencias: 0, pctAsistencia: 77.78, pctTardanza: 22.22, pctAusencia: 0.0, pctPuntualidad: 77.78, incidencias: 4, negativas: 3, positivas: 1, graves: 1, moderadas: 1, menores: 1, punteo: 8.88, variacionPunteo: 3.0}, {k: '3', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 18, presentes: 13, tardanzas: 1, ausencias: 4, pctAsistencia: 72.22, pctTardanza: 5.56, pctAusencia: 22.22, pctPuntualidad: 92.86, incidencias: 3, negativas: 3, positivas: 0, graves: 0, moderadas: 1, menores: 2, punteo: 9.25, variacionPunteo: 1.5}, {k: '4', idEstudiante: 4, codigoPersonal: 'E-04', estudiante: 'Diego Soto', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 12, presentes: 11, tardanzas: 1, ausencias: 0, pctAsistencia: 91.67, pctTardanza: 8.33, pctAusencia: 0.0, pctPuntualidad: 91.67, incidencias: 0, negativas: 0, positivas: 0, graves: 0, moderadas: 0, menores: 0, punteo: 10.0, variacionPunteo: 0.0}, {k: '5', idEstudiante: 5, codigoPersonal: 'E-05', estudiante: 'Elena Pérez', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 18, presentes: 11, tardanzas: 5, ausencias: 2, pctAsistencia: 61.11, pctTardanza: 27.78, pctAusencia: 11.11, pctPuntualidad: 68.75, incidencias: 0, negativas: 0, positivas: 0, graves: 0, moderadas: 0, menores: 0, punteo: 10.0, variacionPunteo: 0.0}, {k: '6', idEstudiante: 6, codigoPersonal: 'E-06', estudiante: 'Fabio Gómez', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 19, presentes: 19, tardanzas: 0, ausencias: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, incidencias: 0, negativas: 0, positivas: 0, graves: 0, moderadas: 0, menores: 0, punteo: 10.0, variacionPunteo: 0.0}, {k: '7', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 19, presentes: 11, tardanzas: 4, ausencias: 3, pctAsistencia: 57.89, pctTardanza: 21.05, pctAusencia: 15.79, pctPuntualidad: 73.33, incidencias: 3, negativas: 3, positivas: 0, graves: 1, moderadas: 2, menores: 0, punteo: 8.25, variacionPunteo: 4.0}, {k: '9', idEstudiante: 9, codigoPersonal: 'E-09', estudiante: 'Iris Morales Ruiz', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 5, presentes: 3, tardanzas: 1, ausencias: 1, pctAsistencia: 60.0, pctTardanza: 20.0, pctAusencia: 20.0, pctPuntualidad: 75.0, incidencias: 1, negativas: 1, positivas: 0, graves: 0, moderadas: 0, menores: 1, punteo: 9.94, variacionPunteo: 0.0}, {k: '8', idEstudiante: 8, codigoPersonal: 'E-08', estudiante: 'Hugo Castro', grupo: 'INSTITUCION', grupoNombre: 'Institución', registrosEsperados: 12, presentes: 10, tardanzas: 0, ausencias: 1, pctAsistencia: 83.33, pctTardanza: 0.0, pctAusencia: 8.33, pctPuntualidad: 100.0, incidencias: 2, negativas: 1, positivas: 1, graves: 0, moderadas: 0, menores: 1, punteo: 10.0, variacionPunteo: 0.0}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'grupo', 'grupoNombre', 'registrosEsperados', 'presentes', 'tardanzas', 'ausencias', 'incidencias', 'negativas', 'positivas', 'graves', 'moderadas', 'menores'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'punteo', 'variacionPunteo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 118, caso: 'relacion_estudiantes_2026_seccion · relacion_por_estudiante', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, nivel: 'SECCION'}, esperadas: [{k: '1', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', registrosEsperados: 17, presentes: 17, tardanzas: 0, ausencias: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, incidencias: 3, negativas: 2, positivas: 1, graves: 1, moderadas: 0, menores: 1, punteo: 9.25, variacionPunteo: 0.0}, {k: '2', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', registrosEsperados: 17, presentes: 13, tardanzas: 4, ausencias: 0, pctAsistencia: 76.47, pctTardanza: 23.53, pctAusencia: 0.0, pctPuntualidad: 76.47, incidencias: 1, negativas: 1, positivas: 0, graves: 0, moderadas: 0, menores: 1, punteo: 9.88, variacionPunteo: 0.5}, {k: '3', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', registrosEsperados: 17, presentes: 14, tardanzas: 0, ausencias: 3, pctAsistencia: 82.35, pctTardanza: 0.0, pctAusencia: 17.65, pctPuntualidad: 100.0, incidencias: 0, negativas: 0, positivas: 0, graves: 0, moderadas: 0, menores: 0, punteo: 10.0, variacionPunteo: 0.0}, {k: '4', idEstudiante: 4, codigoPersonal: 'E-04', estudiante: 'Diego Soto', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', registrosEsperados: 17, presentes: 10, tardanzas: 6, ausencias: 1, pctAsistencia: 58.82, pctTardanza: 35.29, pctAusencia: 5.88, pctPuntualidad: 62.5, incidencias: 0, negativas: 0, positivas: 0, graves: 0, moderadas: 0, menores: 0, punteo: 10.0, variacionPunteo: 0.0}, {k: '6', idEstudiante: 6, codigoPersonal: 'E-06', estudiante: 'Fabio Gómez', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', registrosEsperados: 17, presentes: 17, tardanzas: 0, ausencias: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, incidencias: 1, negativas: 1, positivas: 0, graves: 0, moderadas: 0, menores: 1, punteo: 9.88, variacionPunteo: -0.5}, {k: '7', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', registrosEsperados: 17, presentes: 10, tardanzas: 4, ausencias: 3, pctAsistencia: 58.82, pctTardanza: 23.53, pctAusencia: 17.65, pctPuntualidad: 71.43, incidencias: 2, negativas: 2, positivas: 0, graves: 0, moderadas: 2, menores: 0, punteo: 9.13, variacionPunteo: 2.0}, {k: '8', idEstudiante: 8, codigoPersonal: 'E-08', estudiante: 'Hugo Castro', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', registrosEsperados: 17, presentes: 15, tardanzas: 1, ausencias: 0, pctAsistencia: 88.24, pctTardanza: 5.88, pctAusencia: 0.0, pctPuntualidad: 93.75, incidencias: 0, negativas: 0, positivas: 0, graves: 0, moderadas: 0, menores: 0, punteo: 10.0, variacionPunteo: 0.0}, {k: '9', idEstudiante: 9, codigoPersonal: 'E-09', estudiante: 'Iris Morales Ruiz', grupo: '7', grupoNombre: '5to Diversificado - Perito Contador, Sección A (2026) · Sabado', registrosEsperados: 4, presentes: 2, tardanzas: 1, ausencias: 1, pctAsistencia: 50.0, pctTardanza: 25.0, pctAusencia: 25.0, pctPuntualidad: 66.67, incidencias: 0, negativas: 0, positivas: 0, graves: 0, moderadas: 0, menores: 0, punteo: 10.0, variacionPunteo: 0.0}, {k: '10', idEstudiante: 10, codigoPersonal: 'E-10', estudiante: 'Jorge Vega', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', registrosEsperados: 11, presentes: 9, tardanzas: 0, ausencias: 2, pctAsistencia: 81.82, pctTardanza: 0.0, pctAusencia: 18.18, pctPuntualidad: 100.0, incidencias: 2, negativas: 2, positivas: 0, graves: 0, moderadas: 1, menores: 1, punteo: 9.25, variacionPunteo: -2.25}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'grupo', 'grupoNombre', 'registrosEsperados', 'presentes', 'tardanzas', 'ausencias', 'incidencias', 'negativas', 'positivas', 'graves', 'moderadas', 'menores'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'punteo', 'variacionPunteo'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH e, i, dj, b, a,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e,
           max(dj.fecha) AS ultimoDia,
           collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           collect(DISTINCT i) AS inscripciones,
           collect(DISTINCT b) AS bimestres,
           count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, inscripciones, bimestres,
             esperados, presentes, tardanzas, ausencias
    }
    // Incidencias aprobadas de la ventana (en las inscripciones de la ventana).
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia)-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE inc.estado = 'APROBADA'
        AND (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS incidencias,
             count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS negativas,
             count(CASE WHEN inc.movimiento = 'SUMA' THEN 1 END) AS positivas,
             count(CASE WHEN inc.clasificacion = 'GRAVE' THEN 1 END) AS graves,
             count(CASE WHEN inc.clasificacion = 'MODERADA' THEN 1 END) AS moderadas,
             count(CASE WHEN inc.clasificacion = 'MENOR' THEN 1 END) AS menores
    }
    // Punteo: promedio de los bimestres de la ventana (10 si no hay fila de
    // punteo); variación: último bimestre de la ventana menos el anterior, solo
    // si estuvo inscrito en el anterior.
    CALL (e, bimestres) {
      UNWIND bimestres AS bx
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
      WITH e, bx, coalesce(ax.punteoActual, 10.0) AS punteoBimestre
      WITH e, avg(punteoBimestre) AS punteoPromedio,
           collect({b: bx, p: punteoBimestre, orden: bx.anio * 10 + bx.unidad}) AS lista
      WITH e, punteoPromedio, reduce(m = lista[0], x IN lista | CASE WHEN x.orden > m.orden THEN x ELSE m END) AS ultimo
      WITH e, punteoPromedio, ultimo.b AS bUltimo, ultimo.p AS punteoUltimo
      OPTIONAL MATCH (bAnterior:Bimestre)-[:SIGUIENTE]->(bUltimo)
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(axAnterior:Actitudinal)-[:DEL_BIMESTRE]->(bAnterior)
      RETURN punteoPromedio AS punteo,
             CASE WHEN bAnterior IS NOT NULL AND EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bAnterior)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
                  THEN punteoUltimo - coalesce(axAnterior.punteoActual, 10.0) END AS variacion
    }
    RETURN e.idEstudiante AS idEstudiante, e.codigoPersonal AS codigoPersonal, e.nombreCompleto AS estudiante,
           grupo, grupoNombre,
           esperados AS registrosEsperados, presentes, tardanzas, ausencias,
           round(100.0 * presentes / esperados, 2) AS pctAsistencia,
           round(100.0 * tardanzas / esperados, 2) AS pctTardanza,
           round(100.0 * ausencias / esperados, 2) AS pctAusencia,
           CASE WHEN presentes + tardanzas = 0 THEN null
                ELSE round(100.0 * presentes / (presentes + tardanzas), 2) END AS pctPuntualidad,
           incidencias, negativas, positivas, graves, moderadas, menores,
           round(punteo, 2) AS punteo,
           round(variacion, 2) AS variacionPunteo
    ORDER BY grupoNombre, estudiante
  }
  RETURN collect({k: coalesce(toString(idEstudiante), 'null'), idEstudiante: idEstudiante, codigoPersonal: codigoPersonal, estudiante: estudiante, grupo: grupo, grupoNombre: grupoNombre, registrosEsperados: registrosEsperados, presentes: presentes, tardanzas: tardanzas, ausencias: ausencias, pctAsistencia: pctAsistencia, pctTardanza: pctTardanza, pctAusencia: pctAusencia, pctPuntualidad: pctPuntualidad, incidencias: incidencias, negativas: negativas, positivas: positivas, graves: graves, moderadas: moderadas, menores: menores, punteo: punteo, variacionPunteo: variacionPunteo}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · relacion_resumen · 2 casos
//   relacion_resumen_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   relacion_resumen_2026_resta: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "movimiento": "RESTA"}

UNWIND [
  {orden: 119, caso: 'relacion_resumen_2025 · relacion_resumen', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '9', estudiantes: 9, rAsistenciaVsPunteo: 0.4413, rAusenciasVsNegativas: 0.45, rTardanzasVsNegativas: 0.2308, rAusenciasVsGraves: 0.1063, rTardanzasVsModeradas: 0.5102, estudiantesConVariacion: 9, rAsistenciaVsVariacionPunteo: -0.4974, estudiantesConIncidencias: 6, estudiantesSinIncidencias: 3, pctAsistenciaConIncidencias: 75.2, pctAsistenciaSinIncidencias: 84.26}], exactas: ['estudiantes', 'estudiantesConVariacion', 'estudiantesConIncidencias', 'estudiantesSinIncidencias'], aprox: ['pctAsistenciaConIncidencias', 'pctAsistenciaSinIncidencias'], aprox4: ['rAsistenciaVsPunteo', 'rAusenciasVsNegativas', 'rTardanzasVsNegativas', 'rAusenciasVsGraves', 'rTardanzasVsModeradas', 'rAsistenciaVsVariacionPunteo'], conjuntos: [], listas: []},
  {orden: 120, caso: 'relacion_resumen_2026_resta · relacion_resumen', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, movimiento: 'RESTA'}, esperadas: [{k: '9', estudiantes: 9, rAsistenciaVsPunteo: -0.1223, rAusenciasVsNegativas: 0.1179, rTardanzasVsNegativas: -0.1313, rAusenciasVsGraves: -0.3283, rTardanzasVsModeradas: 0.2068, estudiantesConVariacion: 9, rAsistenciaVsVariacionPunteo: -0.3717, estudiantesConIncidencias: 5, estudiantesSinIncidencias: 4, pctAsistenciaConIncidencias: 83.42, pctAsistenciaSinIncidencias: 69.85}], exactas: ['estudiantes', 'estudiantesConVariacion', 'estudiantesConIncidencias', 'estudiantesSinIncidencias'], aprox: ['pctAsistenciaConIncidencias', 'pctAsistenciaSinIncidencias'], aprox4: ['rAsistenciaVsPunteo', 'rAusenciasVsNegativas', 'rTardanzasVsNegativas', 'rAusenciasVsGraves', 'rTardanzasVsModeradas', 'rAsistenciaVsVariacionPunteo'], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH e, i, dj, b, a,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e,
           max(dj.fecha) AS ultimoDia,
           collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           collect(DISTINCT i) AS inscripciones,
           collect(DISTINCT b) AS bimestres,
           count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, inscripciones, bimestres,
             esperados, presentes, tardanzas, ausencias
    }
    // Incidencias aprobadas de la ventana (en las inscripciones de la ventana).
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia)-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE inc.estado = 'APROBADA'
        AND (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS incidencias,
             count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS negativas,
             count(CASE WHEN inc.movimiento = 'SUMA' THEN 1 END) AS positivas,
             count(CASE WHEN inc.clasificacion = 'GRAVE' THEN 1 END) AS graves,
             count(CASE WHEN inc.clasificacion = 'MODERADA' THEN 1 END) AS moderadas,
             count(CASE WHEN inc.clasificacion = 'MENOR' THEN 1 END) AS menores
    }
    // Punteo: promedio de los bimestres de la ventana (10 si no hay fila de
    // punteo); variación: último bimestre de la ventana menos el anterior, solo
    // si estuvo inscrito en el anterior.
    CALL (e, bimestres) {
      UNWIND bimestres AS bx
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
      WITH e, bx, coalesce(ax.punteoActual, 10.0) AS punteoBimestre
      WITH e, avg(punteoBimestre) AS punteoPromedio,
           collect({b: bx, p: punteoBimestre, orden: bx.anio * 10 + bx.unidad}) AS lista
      WITH e, punteoPromedio, reduce(m = lista[0], x IN lista | CASE WHEN x.orden > m.orden THEN x ELSE m END) AS ultimo
      WITH e, punteoPromedio, ultimo.b AS bUltimo, ultimo.p AS punteoUltimo
      OPTIONAL MATCH (bAnterior:Bimestre)-[:SIGUIENTE]->(bUltimo)
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(axAnterior:Actitudinal)-[:DEL_BIMESTRE]->(bAnterior)
      RETURN punteoPromedio AS punteo,
             CASE WHEN bAnterior IS NOT NULL AND EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bAnterior)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
                  THEN punteoUltimo - coalesce(axAnterior.punteoActual, 10.0) END AS variacion
    }
    WITH movimiento, esperados, presentes, tardanzas, ausencias, incidencias, negativas, positivas, graves, moderadas,
         punteo, variacion,
         100.0 * presentes / esperados AS x1,
         CASE movimiento WHEN 'RESTA' THEN negativas WHEN 'SUMA' THEN positivas ELSE incidencias END AS alcance
    WITH count(*) AS n,
         sum(x1) AS sx1, sum(punteo) AS sy1, sum(x1 * punteo) AS sxy1, sum(x1 * x1) AS sxx1, sum(punteo * punteo) AS syy1,
         sum(ausencias) AS sx2, sum(negativas) AS sy2, sum(ausencias * negativas) AS sxy2,
         sum(ausencias * ausencias) AS sxx2, sum(negativas * negativas) AS syy2,
         sum(tardanzas) AS sx3, sum(negativas) AS sy3, sum(tardanzas * negativas) AS sxy3,
         sum(tardanzas * tardanzas) AS sxx3, sum(negativas * negativas) AS syy3,
         sum(ausencias) AS sx4, sum(graves) AS sy4, sum(ausencias * graves) AS sxy4,
         sum(ausencias * ausencias) AS sxx4, sum(graves * graves) AS syy4,
         sum(tardanzas) AS sx5, sum(moderadas) AS sy5, sum(tardanzas * moderadas) AS sxy5,
         sum(tardanzas * tardanzas) AS sxx5, sum(moderadas * moderadas) AS syy5,
         count(variacion) AS n6,
         sum(CASE WHEN variacion IS NOT NULL THEN x1 END) AS sx6, sum(variacion) AS sy6, sum(x1 * variacion) AS sxy6,
         sum(CASE WHEN variacion IS NOT NULL THEN x1 * x1 END) AS sxx6, sum(variacion * variacion) AS syy6,
         count(CASE WHEN alcance > 0 THEN 1 END) AS estudiantesConIncidencias,
         count(CASE WHEN alcance = 0 THEN 1 END) AS estudiantesSinIncidencias,
         avg(CASE WHEN alcance > 0 THEN x1 END) AS asistenciaConIncidencias,
         avg(CASE WHEN alcance = 0 THEN x1 END) AS asistenciaSinIncidencias
    RETURN n AS estudiantes,
           CASE WHEN n > 1 AND (n * sxx1 - sx1 * sx1) > 1e-9 AND (n * syy1 - sy1 * sy1) > 1e-9 THEN round((n * sxy1 - sx1 * sy1) / sqrt((n * sxx1 - sx1 * sx1) * (n * syy1 - sy1 * sy1)), 4) END AS rAsistenciaVsPunteo,
           CASE WHEN n > 1 AND (n * sxx2 - sx2 * sx2) > 1e-9 AND (n * syy2 - sy2 * sy2) > 1e-9 THEN round((n * sxy2 - sx2 * sy2) / sqrt((n * sxx2 - sx2 * sx2) * (n * syy2 - sy2 * sy2)), 4) END AS rAusenciasVsNegativas,
           CASE WHEN n > 1 AND (n * sxx3 - sx3 * sx3) > 1e-9 AND (n * syy3 - sy3 * sy3) > 1e-9 THEN round((n * sxy3 - sx3 * sy3) / sqrt((n * sxx3 - sx3 * sx3) * (n * syy3 - sy3 * sy3)), 4) END AS rTardanzasVsNegativas,
           CASE WHEN n > 1 AND (n * sxx4 - sx4 * sx4) > 1e-9 AND (n * syy4 - sy4 * sy4) > 1e-9 THEN round((n * sxy4 - sx4 * sy4) / sqrt((n * sxx4 - sx4 * sx4) * (n * syy4 - sy4 * sy4)), 4) END AS rAusenciasVsGraves,
           CASE WHEN n > 1 AND (n * sxx5 - sx5 * sx5) > 1e-9 AND (n * syy5 - sy5 * sy5) > 1e-9 THEN round((n * sxy5 - sx5 * sy5) / sqrt((n * sxx5 - sx5 * sx5) * (n * syy5 - sy5 * sy5)), 4) END AS rTardanzasVsModeradas,
           n6 AS estudiantesConVariacion,
           CASE WHEN n6 > 1 AND (n6 * sxx6 - sx6 * sx6) > 1e-9 AND (n6 * syy6 - sy6 * sy6) > 1e-9 THEN round((n6 * sxy6 - sx6 * sy6) / sqrt((n6 * sxx6 - sx6 * sx6) * (n6 * syy6 - sy6 * sy6)), 4) END AS rAsistenciaVsVariacionPunteo,
           estudiantesConIncidencias, estudiantesSinIncidencias,
           round(asistenciaConIncidencias, 2) AS pctAsistenciaConIncidencias,
           round(asistenciaSinIncidencias, 2) AS pctAsistenciaSinIncidencias
  }
  RETURN collect({k: coalesce(toString(estudiantes), 'null'), estudiantes: estudiantes, rAsistenciaVsPunteo: rAsistenciaVsPunteo, rAusenciasVsNegativas: rAusenciasVsNegativas, rTardanzasVsNegativas: rTardanzasVsNegativas, rAusenciasVsGraves: rAusenciasVsGraves, rTardanzasVsModeradas: rTardanzasVsModeradas, estudiantesConVariacion: estudiantesConVariacion, rAsistenciaVsVariacionPunteo: rAsistenciaVsVariacionPunteo, estudiantesConIncidencias: estudiantesConIncidencias, estudiantesSinIncidencias: estudiantesSinIncidencias, pctAsistenciaConIncidencias: pctAsistenciaConIncidencias, pctAsistenciaSinIncidencias: pctAsistenciaSinIncidencias}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · relacion_por_rango_asistencia · 2 casos
//   relacion_rangos_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   relacion_rangos_dos_anios: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31"}

UNWIND [
  {orden: 121, caso: 'relacion_rangos_2025 · relacion_por_rango_asistencia', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '1. menos de 70%', rangoAsistencia: '1. menos de 70%', estudiantes: 3, incidencias: 4, promedioIncidencias: 1.33, promedioNegativas: 1.33, promedioGraves: 0.33, promedioModeradas: 0.67, promedioPunteo: 9.4}, {k: '2. 70% a menos de 80%', rangoAsistencia: '2. 70% a menos de 80%', estudiantes: 2, incidencias: 7, promedioIncidencias: 3.5, promedioNegativas: 3.0, promedioGraves: 0.5, promedioModeradas: 1.0, promedioPunteo: 9.06}, {k: '3. 80% a menos de 90%', rangoAsistencia: '3. 80% a menos de 90%', estudiantes: 1, incidencias: 2, promedioIncidencias: 2.0, promedioNegativas: 1.0, promedioGraves: 0.0, promedioModeradas: 0.0, promedioPunteo: 10.0}, {k: '4. 90% a menos de 95%', rangoAsistencia: '4. 90% a menos de 95%', estudiantes: 1, incidencias: 0, promedioIncidencias: 0.0, promedioNegativas: 0.0, promedioGraves: 0.0, promedioModeradas: 0.0, promedioPunteo: 10.0}, {k: '5. 95% o más', rangoAsistencia: '5. 95% o más', estudiantes: 2, incidencias: 3, promedioIncidencias: 1.5, promedioNegativas: 1.0, promedioGraves: 0.0, promedioModeradas: 0.0, promedioPunteo: 9.91}], exactas: ['rangoAsistencia', 'estudiantes', 'incidencias'], aprox: ['promedioIncidencias', 'promedioNegativas', 'promedioGraves', 'promedioModeradas', 'promedioPunteo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 122, caso: 'relacion_rangos_dos_anios · relacion_por_rango_asistencia', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31'}, esperadas: [{k: '1. menos de 70%', rangoAsistencia: '1. menos de 70%', estudiantes: 3, incidencias: 6, promedioIncidencias: 2.0, promedioNegativas: 2.0, promedioGraves: 0.33, promedioModeradas: 1.33, promedioPunteo: 9.55}, {k: '2. 70% a menos de 80%', rangoAsistencia: '2. 70% a menos de 80%', estudiantes: 3, incidencias: 8, promedioIncidencias: 2.67, promedioNegativas: 2.33, promedioGraves: 0.33, promedioModeradas: 0.67, promedioPunteo: 9.67}, {k: '3. 80% a menos de 90%', rangoAsistencia: '3. 80% a menos de 90%', estudiantes: 2, incidencias: 4, promedioIncidencias: 2.0, promedioNegativas: 1.5, promedioGraves: 0.0, promedioModeradas: 0.5, promedioPunteo: 9.63}, {k: '5. 95% o más', rangoAsistencia: '5. 95% o más', estudiantes: 2, incidencias: 7, promedioIncidencias: 3.5, promedioNegativas: 2.5, promedioGraves: 0.5, promedioModeradas: 0.0, promedioPunteo: 9.73}], exactas: ['rangoAsistencia', 'estudiantes', 'incidencias'], aprox: ['promedioIncidencias', 'promedioNegativas', 'promedioGraves', 'promedioModeradas', 'promedioPunteo'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH e, i, dj, b, a,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e,
           max(dj.fecha) AS ultimoDia,
           collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           collect(DISTINCT i) AS inscripciones,
           collect(DISTINCT b) AS bimestres,
           count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, inscripciones, bimestres,
             esperados, presentes, tardanzas, ausencias
    }
    // Incidencias aprobadas de la ventana (en las inscripciones de la ventana).
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia)-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE inc.estado = 'APROBADA'
        AND (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS incidencias,
             count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS negativas,
             count(CASE WHEN inc.movimiento = 'SUMA' THEN 1 END) AS positivas,
             count(CASE WHEN inc.clasificacion = 'GRAVE' THEN 1 END) AS graves,
             count(CASE WHEN inc.clasificacion = 'MODERADA' THEN 1 END) AS moderadas,
             count(CASE WHEN inc.clasificacion = 'MENOR' THEN 1 END) AS menores
    }
    // Punteo: promedio de los bimestres de la ventana (10 si no hay fila de
    // punteo); variación: último bimestre de la ventana menos el anterior, solo
    // si estuvo inscrito en el anterior.
    CALL (e, bimestres) {
      UNWIND bimestres AS bx
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
      WITH e, bx, coalesce(ax.punteoActual, 10.0) AS punteoBimestre
      WITH e, avg(punteoBimestre) AS punteoPromedio,
           collect({b: bx, p: punteoBimestre, orden: bx.anio * 10 + bx.unidad}) AS lista
      WITH e, punteoPromedio, reduce(m = lista[0], x IN lista | CASE WHEN x.orden > m.orden THEN x ELSE m END) AS ultimo
      WITH e, punteoPromedio, ultimo.b AS bUltimo, ultimo.p AS punteoUltimo
      OPTIONAL MATCH (bAnterior:Bimestre)-[:SIGUIENTE]->(bUltimo)
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(axAnterior:Actitudinal)-[:DEL_BIMESTRE]->(bAnterior)
      RETURN punteoPromedio AS punteo,
             CASE WHEN bAnterior IS NOT NULL AND EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bAnterior)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
                  THEN punteoUltimo - coalesce(axAnterior.punteoActual, 10.0) END AS variacion
    }
    WITH 100.0 * presentes / esperados AS pct, incidencias, negativas, graves, moderadas, menores, punteo
    WITH CASE WHEN pct < 70 THEN '1. menos de 70%'
              WHEN pct < 80 THEN '2. 70% a menos de 80%'
              WHEN pct < 90 THEN '3. 80% a menos de 90%'
              WHEN pct < 95 THEN '4. 90% a menos de 95%'
              ELSE '5. 95% o más' END AS rangoAsistencia,
         incidencias, negativas, graves, moderadas, menores, punteo
    RETURN rangoAsistencia,
           count(*) AS estudiantes,
           sum(incidencias) AS incidencias,
           round(avg(incidencias), 2) AS promedioIncidencias,
           round(avg(negativas), 2) AS promedioNegativas,
           round(avg(graves), 2) AS promedioGraves,
           round(avg(moderadas), 2) AS promedioModeradas,
           round(avg(punteo), 2) AS promedioPunteo
    ORDER BY rangoAsistencia
  }
  RETURN collect({k: coalesce(toString(rangoAsistencia), 'null'), rangoAsistencia: rangoAsistencia, estudiantes: estudiantes, incidencias: incidencias, promedioIncidencias: promedioIncidencias, promedioNegativas: promedioNegativas, promedioGraves: promedioGraves, promedioModeradas: promedioModeradas, promedioPunteo: promedioPunteo}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_asistencia_alta · 2 casos
//   patron_ausencias_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   patron_tardanzas_2026: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "estado": "TARDE", "umbralPct": 15, "minimo": 2, "nivel": "JORNADA"}

UNWIND [
  {orden: 123, caso: 'patron_ausencias_2025 · patron_asistencia_alta', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '3', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', registrosEsperados: 18, cantidad: 4, porcentaje: 22.22, porcentajeGrupo: 12.5, vecesElGrupo: 1.78}, {k: '7', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', registrosEsperados: 19, cantidad: 3, porcentaje: 15.79, porcentajeGrupo: 8.0, vecesElGrupo: 1.97}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'grupo', 'grupoNombre', 'registrosEsperados', 'cantidad'], aprox: ['porcentaje', 'porcentajeGrupo', 'vecesElGrupo'], aprox4: [], conjuntos: [], listas: []},
  {orden: 124, caso: 'patron_tardanzas_2026 · patron_asistencia_alta', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, estado: 'TARDE', umbralPct: 15, minimo: 2, nivel: 'JORNADA'}, esperadas: [{k: '2', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', grupo: '1', grupoNombre: 'Matutina', registrosEsperados: 17, cantidad: 4, porcentaje: 23.53, porcentajeGrupo: 12.66, vecesElGrupo: 1.86}, {k: '4', idEstudiante: 4, codigoPersonal: 'E-04', estudiante: 'Diego Soto', grupo: '1', grupoNombre: 'Matutina', registrosEsperados: 17, cantidad: 6, porcentaje: 35.29, porcentajeGrupo: 12.66, vecesElGrupo: 2.79}, {k: '7', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', grupo: '2', grupoNombre: 'Vespertina', registrosEsperados: 17, cantidad: 4, porcentaje: 23.53, porcentajeGrupo: 9.8, vecesElGrupo: 2.4}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'grupo', 'grupoNombre', 'registrosEsperados', 'cantidad'], aprox: ['porcentaje', 'porcentajeGrupo', 'vecesElGrupo'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH p, hoy, ahora, coalesce(p.nivel, 'SECCION') AS nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo,
         coalesce(p.estado, 'AUSENTE') AS estadoBuscado,
         toFloat(coalesce(p.umbralPct, 10)) AS umbralPct,
         toInteger(coalesce(p.minimo, 3)) AS minimo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo, estadoBuscado) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH e, dj, a, estadoBuscado,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e, max(dj.fecha) AS ultimoDia, collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           count(*) AS esperados,
           count(CASE WHEN a.estado = estadoBuscado THEN 1 END) AS cantidad
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, esperados, cantidad
    }
    WITH grupo, grupoNombre, umbralPct, minimo,
         collect({e: e, esperados: esperados, cantidad: cantidad}) AS estudiantes,
         100.0 * sum(cantidad) / sum(esperados) AS pctGrupo
    UNWIND estudiantes AS x
    WITH grupo, grupoNombre, pctGrupo, x, 100.0 * x.cantidad / x.esperados AS pct, umbralPct, minimo
    WHERE pct >= umbralPct AND x.cantidad >= minimo
    RETURN x.e.idEstudiante AS idEstudiante, x.e.codigoPersonal AS codigoPersonal, x.e.nombreCompleto AS estudiante,
           grupo, grupoNombre,
           x.esperados AS registrosEsperados, x.cantidad AS cantidad,
           round(pct, 2) AS porcentaje,
           round(pctGrupo, 2) AS porcentajeGrupo,
           CASE WHEN pctGrupo > 0 THEN round(pct / pctGrupo, 2) END AS vecesElGrupo
    ORDER BY porcentaje DESC, cantidad DESC, estudiante
  }
  RETURN collect({k: coalesce(toString(idEstudiante), 'null'), idEstudiante: idEstudiante, codigoPersonal: codigoPersonal, estudiante: estudiante, grupo: grupo, grupoNombre: grupoNombre, registrosEsperados: registrosEsperados, cantidad: cantidad, porcentaje: porcentaje, porcentajeGrupo: porcentajeGrupo, vecesElGrupo: vecesElGrupo}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_reincidencia · 2 casos
//   patron_reincidencia_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   patron_reincidencia_2026_minimo1: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "minimo": 1}

UNWIND [
  {orden: 125, caso: 'patron_reincidencia_2025 · patron_reincidencia', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '2', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], incidenciasNegativas: 3, graves: 1, moderadas: 1, menores: 1, puntosRestados: 5.5, detalle: ['2025-03-04 MODERADA', '2025-03-11 MENOR', '2025-03-18 GRAVE'], diasEntrePrimeraYUltima: 14}, {k: '3', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', secciones: ['1ro Primaria, Sección A (2025) · Matutina', '1ro Primaria, Sección B (2025) · Matutina'], incidenciasNegativas: 3, graves: 0, moderadas: 1, menores: 2, puntosRestados: 3.0, detalle: ['2025-03-04 MENOR', '2025-03-12 MENOR', '2025-03-19 MODERADA'], diasEntrePrimeraYUltima: 15}, {k: '7', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['1ro Básico, Sección A (2025) · Vespertina'], incidenciasNegativas: 3, graves: 1, moderadas: 2, menores: 0, puntosRestados: 7.0, detalle: ['2025-03-05 MODERADA', '2025-03-06 MODERADA', '2025-03-20 GRAVE'], diasEntrePrimeraYUltima: 15}, {k: '1', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], incidenciasNegativas: 2, graves: 0, moderadas: 0, menores: 2, puntosRestados: 1.25, detalle: ['2025-03-24 MENOR', '2025-03-29 MENOR'], diasEntrePrimeraYUltima: 5}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'diasEntrePrimeraYUltima'], aprox: ['puntosRestados'], aprox4: [], conjuntos: ['secciones', 'detalle'], listas: []},
  {orden: 126, caso: 'patron_reincidencia_2026_minimo1 · patron_reincidencia', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, minimo: 1}, esperadas: [{k: '1', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['2do Primaria, Sección A (2026) · Matutina'], incidenciasNegativas: 2, graves: 1, moderadas: 0, menores: 1, puntosRestados: 4.0, detalle: ['2026-09-08 GRAVE', '2026-09-17 MENOR'], diasEntrePrimeraYUltima: 9}, {k: '7', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], incidenciasNegativas: 2, graves: 0, moderadas: 2, menores: 0, puntosRestados: 3.5, detalle: ['2026-09-10 MODERADA', '2026-09-24 MODERADA'], diasEntrePrimeraYUltima: 14}, {k: '2', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', secciones: ['2do Primaria, Sección A (2026) · Matutina'], incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, puntosRestados: 0.5, detalle: ['2026-09-22 MENOR'], diasEntrePrimeraYUltima: 0}, {k: '10', idEstudiante: 10, codigoPersonal: 'E-10', estudiante: 'Jorge Vega', secciones: ['2do Primaria, Sección A (2026) · Matutina'], incidenciasNegativas: 2, graves: 0, moderadas: 1, menores: 1, puntosRestados: 2.25, detalle: ['2026-09-29 MODERADA', '2026-09-30 MENOR'], diasEntrePrimeraYUltima: 1}, {k: '6', idEstudiante: 6, codigoPersonal: 'E-06', estudiante: 'Fabio Gómez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], incidenciasNegativas: 1, graves: 0, moderadas: 0, menores: 1, puntosRestados: 0.5, detalle: ['2026-09-29 MENOR'], diasEntrePrimeraYUltima: 0}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'incidenciasNegativas', 'graves', 'moderadas', 'menores', 'diasEntrePrimeraYUltima'], aprox: ['puntosRestados'], aprox4: [], conjuntos: ['secciones', 'detalle'], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo, toInteger(coalesce(p.minimo, 2)) AS minimo
    MATCH (inc:Incidencia {estado: 'APROBADA', movimiento: 'RESTA'})-[:EN_DIA]->(dj:DiaJornada)-[:EN_BIMESTRE]->(b:Bimestre)
    WHERE (desde IS NULL OR dj.fecha >= desde)
      AND (hasta IS NULL OR dj.fecha <= hasta)
      AND (idPeriodo IS NULL OR b.idPeriodo = idPeriodo)
    MATCH (inc)-[:EN_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
          (s)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico),
          (i)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
    WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
      AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
      AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
      AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
      AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
    OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
    WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
    WITH e, inc, s, minimo
    ORDER BY inc.fecha
    WITH e, minimo, collect(inc) AS incidencias, collect(DISTINCT s.nombre) AS secciones,
         min(inc.fecha) AS primera, max(inc.fecha) AS ultima
    WHERE size(incidencias) >= minimo
    RETURN e.idEstudiante AS idEstudiante, e.codigoPersonal AS codigoPersonal, e.nombreCompleto AS estudiante,
           secciones,
           size(incidencias) AS incidenciasNegativas,
           size([x IN incidencias WHERE x.clasificacion = 'GRAVE']) AS graves,
           size([x IN incidencias WHERE x.clasificacion = 'MODERADA']) AS moderadas,
           size([x IN incidencias WHERE x.clasificacion = 'MENOR']) AS menores,
           round(reduce(t = 0.0, x IN incidencias | t + x.puntos), 2) AS puntosRestados,
           [x IN incidencias | toString(x.fecha) + ' ' + x.clasificacion] AS detalle,
           duration.inDays(primera, ultima).days AS diasEntrePrimeraYUltima
    ORDER BY incidenciasNegativas DESC, puntosRestados DESC, estudiante
  }
  RETURN collect({k: coalesce(toString(idEstudiante), 'null'), idEstudiante: idEstudiante, codigoPersonal: codigoPersonal, estudiante: estudiante, secciones: secciones, incidenciasNegativas: incidenciasNegativas, graves: graves, moderadas: moderadas, menores: menores, puntosRestados: puntosRestados, detalle: detalle, diasEntrePrimeraYUltima: diasEntrePrimeraYUltima}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_concentracion_incidencias · 2 casos
//   patron_concentracion_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   patron_concentracion_jornada: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31", "nivel": "JORNADA", "factor": 1.1}

UNWIND [
  {orden: 127, caso: 'patron_concentracion_2025 · patron_concentracion_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '1', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', estudiantesActivos: 3, incidencias: 7, estudiantesAfectados: 3, incidenciasPor100: 233.33, incidenciasPor100Institucional: 144.44, vecesLaInstitucion: 1.62}], exactas: ['grupo', 'grupoNombre', 'estudiantesActivos', 'incidencias', 'estudiantesAfectados'], aprox: ['incidenciasPor100', 'incidenciasPor100Institucional', 'vecesLaInstitucion'], aprox4: [], conjuntos: [], listas: []},
  {orden: 128, caso: 'patron_concentracion_jornada · patron_concentracion_incidencias', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', nivel: 'JORNADA', factor: 1.1}, esperadas: [{k: '2', grupo: '2', grupoNombre: 'Vespertina', estudiantesActivos: 3, incidencias: 7, estudiantesAfectados: 3, incidenciasPor100: 233.33, incidenciasPor100Institucional: 210.0, vecesLaInstitucion: 1.11}], exactas: ['grupo', 'grupoNombre', 'estudiantesActivos', 'incidencias', 'estudiantesAfectados'], aprox: ['incidenciasPor100', 'incidenciasPor100Institucional', 'vecesLaInstitucion'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH p, hoy, ahora, coalesce(p.nivel, 'SECCION') AS nivel, agrupacion, enCurso, idPeriodo,
         coalesce(p.movimiento, 'RESTA') AS movimiento, desde, hasta, anioPeriodo,
         toFloat(coalesce(p.factor, 1.5)) AS factor
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      WITH e,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      RETURN grupo, grupoNombre, collect(DISTINCT e) AS poblacion, 0 AS alcance, 0 AS afectados
      UNION ALL
      MATCH (inc:Incidencia {estado: 'APROBADA'})-[:EN_DIA]->(dj:DiaJornada)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE (desde IS NULL OR dj.fecha >= desde)
        AND (hasta IS NULL OR dj.fecha <= hasta)
        AND (idPeriodo IS NULL OR b.idPeriodo = idPeriodo)
        AND inc.movimiento = movimiento
      MATCH (inc)-[:EN_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
            (s)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico),
            (i)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      WITH inc, e,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      RETURN grupo, grupoNombre, [] AS poblacion, count(inc) AS alcance, count(DISTINCT e) AS afectados
    }
    WITH factor, grupo, grupoNombre,
         reduce(t = [], l IN collect(poblacion) | t + l) AS poblacion,
         sum(alcance) AS incidencias, sum(afectados) AS afectados
    WITH factor,
         collect({grupo: grupo, nombre: grupoNombre, activos: size(poblacion), incidencias: incidencias, afectados: afectados}) AS filas,
         sum(incidencias) AS totalIncidencias,
         collect(poblacion) AS poblaciones
    CALL (poblaciones) {
      UNWIND poblaciones AS lista
      UNWIND lista AS est
      RETURN count(DISTINCT est) AS totalActivos
    }
    WITH factor, filas, CASE WHEN totalActivos > 0 THEN 100.0 * totalIncidencias / totalActivos END AS tasaInstitucional
    UNWIND filas AS f
    WITH f, tasaInstitucional, factor,
         CASE WHEN f.activos > 0 THEN 100.0 * f.incidencias / f.activos END AS tasa
    WHERE tasa IS NOT NULL AND tasaInstitucional > 0 AND tasa >= factor * tasaInstitucional
    RETURN f.grupo AS grupo, f.nombre AS grupoNombre, f.activos AS estudiantesActivos,
           f.incidencias AS incidencias, f.afectados AS estudiantesAfectados,
           round(tasa, 2) AS incidenciasPor100,
           round(tasaInstitucional, 2) AS incidenciasPor100Institucional,
           round(tasa / tasaInstitucional, 2) AS vecesLaInstitucion
    ORDER BY incidenciasPor100 DESC, grupoNombre
  }
  RETURN collect({k: coalesce(toString(grupo), 'null'), grupo: grupo, grupoNombre: grupoNombre, estudiantesActivos: estudiantesActivos, incidencias: incidencias, estudiantesAfectados: estudiantesAfectados, incidenciasPor100: incidenciasPor100, incidenciasPor100Institucional: incidenciasPor100Institucional, vecesLaInstitucion: vecesLaInstitucion}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_cambio_punteo · 4 casos
//   patron_cambio_punteo_todos: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "umbral": 2}
//   patron_cambio_punteo_2026: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "umbral": 1}
//   patron_cambio_punteo_2025_medio: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "umbral": 0.5}
//   patron_cambio_punteo_antes_de_b4: $p = {"hoy": "2026-09-25", "umbral": 1, "anio": 2026}

UNWIND [
  {orden: 129, caso: 'patron_cambio_punteo_todos · patron_cambio_punteo', p: {hoy: '2026-10-01', ahora: '06:00:00', umbral: 2}, esperadas: [{k: '7|2025-B2', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['1ro Básico, Sección A (2025) · Vespertina'], bimestreAnterior: '2025-B1', bimestre: '2025-B2', punteoAnterior: 7.0, punteoActual: 10.0, cambio: 3.0, tendencia: 'MEJORA'}, {k: '2|2025-B3', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], bimestreAnterior: '2025-B2', bimestre: '2025-B3', punteoAnterior: 9.5, punteoActual: 7.0, cambio: -2.5, tendencia: 'DETERIORO'}, {k: '7|2025-B3', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['1ro Básico, Sección A (2025) · Vespertina'], bimestreAnterior: '2025-B2', bimestre: '2025-B3', punteoAnterior: 10.0, punteoActual: 6.0, cambio: -4.0, tendencia: 'DETERIORO'}, {k: '2|2025-B4', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], bimestreAnterior: '2025-B3', bimestre: '2025-B4', punteoAnterior: 7.0, punteoActual: 10.0, cambio: 3.0, tendencia: 'MEJORA'}, {k: '7|2025-B4', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['1ro Básico, Sección A (2025) · Vespertina'], bimestreAnterior: '2025-B3', bimestre: '2025-B4', punteoAnterior: 6.0, punteoActual: 10.0, cambio: 4.0, tendencia: 'MEJORA'}, {k: '1|2026-B1', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2025-B4', bimestre: '2026-B1', punteoAnterior: 9.25, punteoActual: 7.0, cambio: -2.25, tendencia: 'DETERIORO'}, {k: '1|2026-B2', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2026-B1', bimestre: '2026-B2', punteoAnterior: 7.0, punteoActual: 10.0, cambio: 3.0, tendencia: 'MEJORA'}, {k: '7|2026-B3', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2026-B2', bimestre: '2026-B3', punteoAnterior: 10.0, punteoActual: 8.0, cambio: -2.0, tendencia: 'DETERIORO'}, {k: '7|2026-B4', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2026-B3', bimestre: '2026-B4', punteoAnterior: 8.0, punteoActual: 10.0, cambio: 2.0, tendencia: 'MEJORA'}, {k: '10|2026-B4', idEstudiante: 10, codigoPersonal: 'E-10', estudiante: 'Jorge Vega', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2026-B3', bimestre: '2026-B4', punteoAnterior: 10.0, punteoActual: 7.75, cambio: -2.25, tendencia: 'DETERIORO'}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'bimestreAnterior', 'bimestre', 'tendencia'], aprox: ['punteoAnterior', 'punteoActual', 'cambio'], aprox4: [], conjuntos: ['secciones'], listas: []},
  {orden: 130, caso: 'patron_cambio_punteo_2026 · patron_cambio_punteo', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, umbral: 1}, esperadas: [{k: '1|2026-B1', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2025-B4', bimestre: '2026-B1', punteoAnterior: 9.25, punteoActual: 7.0, cambio: -2.25, tendencia: 'DETERIORO'}, {k: '7|2026-B1', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2025-B4', bimestre: '2026-B1', punteoAnterior: 10.0, punteoActual: 8.5, cambio: -1.5, tendencia: 'DETERIORO'}, {k: '1|2026-B2', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2026-B1', bimestre: '2026-B2', punteoAnterior: 7.0, punteoActual: 10.0, cambio: 3.0, tendencia: 'MEJORA'}, {k: '7|2026-B2', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2026-B1', bimestre: '2026-B2', punteoAnterior: 8.5, punteoActual: 10.0, cambio: 1.5, tendencia: 'MEJORA'}, {k: '7|2026-B3', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2026-B2', bimestre: '2026-B3', punteoAnterior: 10.0, punteoActual: 8.0, cambio: -2.0, tendencia: 'DETERIORO'}, {k: '7|2026-B4', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2026-B3', bimestre: '2026-B4', punteoAnterior: 8.0, punteoActual: 10.0, cambio: 2.0, tendencia: 'MEJORA'}, {k: '10|2026-B4', idEstudiante: 10, codigoPersonal: 'E-10', estudiante: 'Jorge Vega', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2026-B3', bimestre: '2026-B4', punteoAnterior: 10.0, punteoActual: 7.75, cambio: -2.25, tendencia: 'DETERIORO'}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'bimestreAnterior', 'bimestre', 'tendencia'], aprox: ['punteoAnterior', 'punteoActual', 'cambio'], aprox4: [], conjuntos: ['secciones'], listas: []},
  {orden: 131, caso: 'patron_cambio_punteo_2025_medio · patron_cambio_punteo', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, umbral: 0.5}, esperadas: [{k: '2|2025-B2', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], bimestreAnterior: '2025-B1', bimestre: '2025-B2', punteoAnterior: 9.0, punteoActual: 9.5, cambio: 0.5, tendencia: 'MEJORA'}, {k: '3|2025-B2', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], bimestreAnterior: '2025-B1', bimestre: '2025-B2', punteoAnterior: 9.5, punteoActual: 9.0, cambio: -0.5, tendencia: 'DETERIORO'}, {k: '7|2025-B2', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['1ro Básico, Sección A (2025) · Vespertina'], bimestreAnterior: '2025-B1', bimestre: '2025-B2', punteoAnterior: 7.0, punteoActual: 10.0, cambio: 3.0, tendencia: 'MEJORA'}, {k: '2|2025-B3', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], bimestreAnterior: '2025-B2', bimestre: '2025-B3', punteoAnterior: 9.5, punteoActual: 7.0, cambio: -2.5, tendencia: 'DETERIORO'}, {k: '7|2025-B3', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['1ro Básico, Sección A (2025) · Vespertina'], bimestreAnterior: '2025-B2', bimestre: '2025-B3', punteoAnterior: 10.0, punteoActual: 6.0, cambio: -4.0, tendencia: 'DETERIORO'}, {k: '3|2025-B3', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', secciones: ['1ro Primaria, Sección B (2025) · Matutina'], bimestreAnterior: '2025-B2', bimestre: '2025-B3', punteoAnterior: 9.0, punteoActual: 8.5, cambio: -0.5, tendencia: 'DETERIORO'}, {k: '1|2025-B4', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], bimestreAnterior: '2025-B3', bimestre: '2025-B4', punteoAnterior: 10.0, punteoActual: 9.25, cambio: -0.75, tendencia: 'DETERIORO'}, {k: '2|2025-B4', idEstudiante: 2, codigoPersonal: 'E-02', estudiante: 'Bruno Méndez', secciones: ['1ro Primaria, Sección A (2025) · Matutina'], bimestreAnterior: '2025-B3', bimestre: '2025-B4', punteoAnterior: 7.0, punteoActual: 10.0, cambio: 3.0, tendencia: 'MEJORA'}, {k: '7|2025-B4', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['1ro Básico, Sección A (2025) · Vespertina'], bimestreAnterior: '2025-B3', bimestre: '2025-B4', punteoAnterior: 6.0, punteoActual: 10.0, cambio: 4.0, tendencia: 'MEJORA'}, {k: '3|2025-B4', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', secciones: ['1ro Primaria, Sección B (2025) · Matutina'], bimestreAnterior: '2025-B3', bimestre: '2025-B4', punteoAnterior: 8.5, punteoActual: 10.0, cambio: 1.5, tendencia: 'MEJORA'}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'bimestreAnterior', 'bimestre', 'tendencia'], aprox: ['punteoAnterior', 'punteoActual', 'cambio'], aprox4: [], conjuntos: ['secciones'], listas: []},
  {orden: 132, caso: 'patron_cambio_punteo_antes_de_b4 · patron_cambio_punteo', p: {hoy: '2026-09-25', umbral: 1, anio: 2026}, esperadas: [{k: '1|2026-B1', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2025-B4', bimestre: '2026-B1', punteoAnterior: 9.25, punteoActual: 7.0, cambio: -2.25, tendencia: 'DETERIORO'}, {k: '7|2026-B1', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2025-B4', bimestre: '2026-B1', punteoAnterior: 10.0, punteoActual: 8.5, cambio: -1.5, tendencia: 'DETERIORO'}, {k: '1|2026-B2', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', secciones: ['2do Primaria, Sección A (2026) · Matutina'], bimestreAnterior: '2026-B1', bimestre: '2026-B2', punteoAnterior: 7.0, punteoActual: 10.0, cambio: 3.0, tendencia: 'MEJORA'}, {k: '7|2026-B2', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2026-B1', bimestre: '2026-B2', punteoAnterior: 8.5, punteoActual: 10.0, cambio: 1.5, tendencia: 'MEJORA'}, {k: '7|2026-B3', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', secciones: ['2do Básico, Sección A (2026) · Vespertina'], bimestreAnterior: '2026-B2', bimestre: '2026-B3', punteoAnterior: 10.0, punteoActual: 8.0, cambio: -2.0, tendencia: 'DETERIORO'}], exactas: ['idEstudiante', 'codigoPersonal', 'estudiante', 'bimestreAnterior', 'bimestre', 'tendencia'], aprox: ['punteoAnterior', 'punteoActual', 'cambio'], aprox4: [], conjuntos: ['secciones'], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p, toFloat(coalesce(p.umbral, 2)) AS umbral,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy
    MATCH (b1:Bimestre)-[:SIGUIENTE]->(b2:Bimestre)
    WHERE (p.anio IS NULL OR b2.anio = toInteger(p.anio))
      AND (p.idPeriodo IS NULL OR b2.idPeriodo = toInteger(p.idPeriodo))
    // Inscritos en el bimestre final (sección y filtros del bimestre final)
    MATCH (e:Estudiante)-[:TIENE_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
          (s)-[:DE_GRADO]->(:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
    WHERE s.anio = b2.anio
      AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      AND (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
      AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
      AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
      AND EXISTS { MATCH (j)-[:TIENE_DIA]->(d2:DiaAcademico)-[:EN_BIMESTRE]->(b2)
                   WHERE d2.fecha >= i.fechaInicio AND d2.fecha <= i.fechaFinEfectiva AND d2.fecha < hoy }
    WITH umbral, b1, b2, e, collect(DISTINCT s.nombre) AS secciones
    // ... y en el bimestre anterior
    WHERE EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(i1:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)
                         -[:TIENE_DIA]->(d1:DiaAcademico)-[:EN_BIMESTRE]->(b1)
                   WHERE d1.fecha >= i1.fechaInicio AND d1.fecha <= i1.fechaFinEfectiva }
    OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(a1:Actitudinal)-[:DEL_BIMESTRE]->(b1)
    OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(a2:Actitudinal)-[:DEL_BIMESTRE]->(b2)
    WITH e, b1, b2, secciones, umbral,
         coalesce(a1.punteoActual, 10.0) AS punteo1, coalesce(a2.punteoActual, 10.0) AS punteo2
    WHERE abs(punteo2 - punteo1) >= umbral
    RETURN e.idEstudiante AS idEstudiante, e.codigoPersonal AS codigoPersonal, e.nombreCompleto AS estudiante,
           secciones,
           b1.clave AS bimestreAnterior, b2.clave AS bimestre,
           punteo1 AS punteoAnterior, punteo2 AS punteoActual,
           round(punteo2 - punteo1, 2) AS cambio,
           CASE WHEN punteo2 > punteo1 THEN 'MEJORA' ELSE 'DETERIORO' END AS tendencia
    ORDER BY abs(cambio) DESC, bimestre, estudiante
  }
  RETURN collect({k: coalesce(toString(idEstudiante), 'null') + '|' + coalesce(toString(bimestre), 'null'), idEstudiante: idEstudiante, codigoPersonal: codigoPersonal, estudiante: estudiante, secciones: secciones, bimestreAnterior: bimestreAnterior, bimestre: bimestre, punteoAnterior: punteoAnterior, punteoActual: punteoActual, cambio: cambio, tendencia: tendencia}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_incidencias_vs_asistencia · 1 casos
//   patron_perfiles_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}

UNWIND [
  {orden: 133, caso: 'patron_perfiles_2025 · patron_incidencias_vs_asistencia', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '1. Sin incidencias negativas', perfil: '1. Sin incidencias negativas', estudiantes: 3, pctAsistencia: 83.67, pctTardanza: 12.24, pctAusencia: 4.08, promedioAusencias: 0.67, promedioTardanzas: 2.0, promedioPunteo: 10.0}, {k: '2. Una incidencia negativa', perfil: '2. Una incidencia negativa', estudiantes: 2, pctAsistencia: 76.47, pctTardanza: 5.88, pctAusencia: 11.76, promedioAusencias: 1.0, promedioTardanzas: 0.5, promedioPunteo: 9.97}, {k: '3. Reincidentes (2 o más)', perfil: '3. Reincidentes (2 o más)', estudiantes: 4, pctAsistencia: 76.71, pctTardanza: 12.33, pctAusencia: 9.59, promedioAusencias: 1.75, promedioTardanzas: 2.25, promedioPunteo: 9.05}], exactas: ['perfil', 'estudiantes'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'promedioAusencias', 'promedioTardanzas', 'promedioPunteo'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH e, i, dj, b, a,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e,
           max(dj.fecha) AS ultimoDia,
           collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           collect(DISTINCT i) AS inscripciones,
           collect(DISTINCT b) AS bimestres,
           count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, inscripciones, bimestres,
             esperados, presentes, tardanzas, ausencias
    }
    // Incidencias aprobadas de la ventana (en las inscripciones de la ventana).
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia)-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE inc.estado = 'APROBADA'
        AND (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS incidencias,
             count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS negativas,
             count(CASE WHEN inc.movimiento = 'SUMA' THEN 1 END) AS positivas,
             count(CASE WHEN inc.clasificacion = 'GRAVE' THEN 1 END) AS graves,
             count(CASE WHEN inc.clasificacion = 'MODERADA' THEN 1 END) AS moderadas,
             count(CASE WHEN inc.clasificacion = 'MENOR' THEN 1 END) AS menores
    }
    // Punteo: promedio de los bimestres de la ventana (10 si no hay fila de
    // punteo); variación: último bimestre de la ventana menos el anterior, solo
    // si estuvo inscrito en el anterior.
    CALL (e, bimestres) {
      UNWIND bimestres AS bx
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
      WITH e, bx, coalesce(ax.punteoActual, 10.0) AS punteoBimestre
      WITH e, avg(punteoBimestre) AS punteoPromedio,
           collect({b: bx, p: punteoBimestre, orden: bx.anio * 10 + bx.unidad}) AS lista
      WITH e, punteoPromedio, reduce(m = lista[0], x IN lista | CASE WHEN x.orden > m.orden THEN x ELSE m END) AS ultimo
      WITH e, punteoPromedio, ultimo.b AS bUltimo, ultimo.p AS punteoUltimo
      OPTIONAL MATCH (bAnterior:Bimestre)-[:SIGUIENTE]->(bUltimo)
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(axAnterior:Actitudinal)-[:DEL_BIMESTRE]->(bAnterior)
      RETURN punteoPromedio AS punteo,
             CASE WHEN bAnterior IS NOT NULL AND EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bAnterior)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
                  THEN punteoUltimo - coalesce(axAnterior.punteoActual, 10.0) END AS variacion
    }
    WITH CASE WHEN negativas >= 2 THEN '3. Reincidentes (2 o más)'
              WHEN negativas = 1 THEN '2. Una incidencia negativa'
              ELSE '1. Sin incidencias negativas' END AS perfil,
         esperados, presentes, tardanzas, ausencias, punteo
    RETURN perfil,
           count(*) AS estudiantes,
           round(100.0 * sum(presentes) / sum(esperados), 2) AS pctAsistencia,
           round(100.0 * sum(tardanzas) / sum(esperados), 2) AS pctTardanza,
           round(100.0 * sum(ausencias) / sum(esperados), 2) AS pctAusencia,
           round(avg(1.0 * ausencias), 2) AS promedioAusencias,
           round(avg(1.0 * tardanzas), 2) AS promedioTardanzas,
           round(avg(punteo), 2) AS promedioPunteo
    ORDER BY perfil
  }
  RETURN collect({k: coalesce(toString(perfil), 'null'), perfil: perfil, estudiantes: estudiantes, pctAsistencia: pctAsistencia, pctTardanza: pctTardanza, pctAusencia: pctAusencia, promedioAusencias: promedioAusencias, promedioTardanzas: promedioTardanzas, promedioPunteo: promedioPunteo}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_secciones_similares · patron_secciones_2025
// $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "minSimilitud": 0.5}

WITH {orden: 134, caso: 'patron_secciones_2025 · patron_secciones_similares', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, minSimilitud: 0.5}, esperadas: [{k: '1ro Primaria, Sección A (2025) · Matutina|1ro Básico, Sección A (2025) · Vespertina', seccionA: '1ro Primaria, Sección A (2025) · Matutina', seccionB: '1ro Básico, Sección A (2025) · Vespertina', similitud: 0.9913, perfilA: [0.867, 0.111, 0.022, 1.0], perfilB: [0.8, 0.08, 0.08, 1.0]}, {k: '1ro Básico, Sección A (2025) · Vespertina|4to Diversificado - Perito Contador, Sección A (2025) · Sabado', seccionA: '1ro Básico, Sección A (2025) · Vespertina', seccionB: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', similitud: 0.9356, perfilA: [0.8, 0.08, 0.08, 1.0], perfilB: [0.6, 0.2, 0.2, 1.0]}, {k: '1ro Primaria, Sección A (2025) · Matutina|4to Diversificado - Perito Contador, Sección A (2025) · Sabado', seccionA: '1ro Primaria, Sección A (2025) · Matutina', seccionB: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', similitud: 0.9004, perfilA: [0.867, 0.111, 0.022, 1.0], perfilB: [0.6, 0.2, 0.2, 1.0]}, {k: '1ro Primaria, Sección B (2025) · Matutina|1ro Básico, Sección A (2025) · Vespertina', seccionA: '1ro Primaria, Sección B (2025) · Matutina', seccionB: '1ro Básico, Sección A (2025) · Vespertina', similitud: 0.6854, perfilA: [0.718, 0.154, 0.128, 0.333], perfilB: [0.8, 0.08, 0.08, 1.0]}, {k: '1ro Primaria, Sección B (2025) · Matutina|4to Diversificado - Perito Contador, Sección A (2025) · Sabado', seccionA: '1ro Primaria, Sección B (2025) · Matutina', seccionB: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', similitud: 0.6823, perfilA: [0.718, 0.154, 0.128, 0.333], perfilB: [0.6, 0.2, 0.2, 1.0]}, {k: '1ro Primaria, Sección A (2025) · Matutina|1ro Primaria, Sección B (2025) · Matutina', seccionA: '1ro Primaria, Sección A (2025) · Matutina', seccionB: '1ro Primaria, Sección B (2025) · Matutina', similitud: 0.6758, perfilA: [0.867, 0.111, 0.022, 1.0], perfilB: [0.718, 0.154, 0.128, 0.333]}], exactas: ['seccionA', 'seccionB'], aprox: [], aprox4: ['similitud'], conjuntos: [], listas: ['perfilA', 'perfilB']} AS caso
CALL (caso) {
  CALL () {
    WITH ({hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, minSimilitud: 0.5}) AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo, toFloat(coalesce(p.minSimilitud, 0.95)) AS minSimilitud
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH s, count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias,
           count(DISTINCT e) AS activos,
           collect(DISTINCT i) AS inscripciones
      RETURN s, esperados, presentes, tardanzas, ausencias, activos, inscripciones
    }
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia {estado: 'APROBADA', movimiento: 'RESTA'})-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS negativas
    }
    WITH minSimilitud, collect({
           s: s,
           v: [1.0 * presentes / esperados, 1.0 * tardanzas / esperados, 1.0 * ausencias / esperados,
               CASE WHEN 1.0 * negativas / activos > 1 THEN 1.0 ELSE 1.0 * negativas / activos END]
         }) AS perfiles
    UNWIND perfiles AS x
    UNWIND perfiles AS y
    WITH minSimilitud, x, y
    WHERE x.s.idGradoSeccion < y.s.idGradoSeccion
    WITH x, y, vector.similarity.euclidean(x.v, y.v) AS similitud, minSimilitud
    WHERE similitud >= minSimilitud
    RETURN x.s.nombre AS seccionA, y.s.nombre AS seccionB,
           round(similitud, 4) AS similitud,
           [k IN x.v | round(k, 3)] AS perfilA,
           [k IN y.v | round(k, 3)] AS perfilB
    ORDER BY similitud DESC, seccionA, seccionB
    LIMIT toInteger(coalesce(({hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, minSimilitud: 0.5}).limite, 50))
  }
  RETURN collect({k: coalesce(toString(seccionA), 'null') + '|' + coalesce(toString(seccionB), 'null'), seccionA: seccionA, seccionB: seccionB, similitud: similitud, perfilA: perfilA, perfilB: perfilB}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_secciones_similares · patron_secciones_dos_anios
// $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31", "minSimilitud": 0.9}

WITH {orden: 135, caso: 'patron_secciones_dos_anios · patron_secciones_similares', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', minSimilitud: 0.9}, esperadas: [{k: '1ro Básico, Sección A (2025) · Vespertina|2do Básico, Sección A (2026) · Vespertina', seccionA: '1ro Básico, Sección A (2025) · Vespertina', seccionB: '2do Básico, Sección A (2026) · Vespertina', similitud: 0.9987, perfilA: [0.8, 0.08, 0.08, 1.0], perfilB: [0.824, 0.098, 0.059, 1.0]}, {k: '2do Primaria, Sección A (2026) · Matutina|2do Básico, Sección A (2026) · Vespertina', seccionA: '2do Primaria, Sección A (2026) · Matutina', seccionB: '2do Básico, Sección A (2026) · Vespertina', similitud: 0.9982, perfilA: [0.797, 0.127, 0.076, 1.0], perfilB: [0.824, 0.098, 0.059, 1.0]}, {k: '1ro Básico, Sección A (2025) · Vespertina|2do Primaria, Sección A (2026) · Matutina', seccionA: '1ro Básico, Sección A (2025) · Vespertina', seccionB: '2do Primaria, Sección A (2026) · Matutina', similitud: 0.9978, perfilA: [0.8, 0.08, 0.08, 1.0], perfilB: [0.797, 0.127, 0.076, 1.0]}, {k: '1ro Primaria, Sección A (2025) · Matutina|2do Básico, Sección A (2026) · Vespertina', seccionA: '1ro Primaria, Sección A (2025) · Matutina', seccionB: '2do Básico, Sección A (2026) · Vespertina', similitud: 0.9966, perfilA: [0.867, 0.111, 0.022, 1.0], perfilB: [0.824, 0.098, 0.059, 1.0]}, {k: '1ro Primaria, Sección A (2025) · Matutina|2do Primaria, Sección A (2026) · Matutina', seccionA: '1ro Primaria, Sección A (2025) · Matutina', seccionB: '2do Primaria, Sección A (2026) · Matutina', similitud: 0.9921, perfilA: [0.867, 0.111, 0.022, 1.0], perfilB: [0.797, 0.127, 0.076, 1.0]}, {k: '1ro Primaria, Sección A (2025) · Matutina|1ro Básico, Sección A (2025) · Vespertina', seccionA: '1ro Primaria, Sección A (2025) · Matutina', seccionB: '1ro Básico, Sección A (2025) · Vespertina', similitud: 0.9913, perfilA: [0.867, 0.111, 0.022, 1.0], perfilB: [0.8, 0.08, 0.08, 1.0]}, {k: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado|2do Primaria, Sección A (2026) · Matutina', seccionA: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', seccionB: '2do Primaria, Sección A (2026) · Matutina', similitud: 0.9436, perfilA: [0.6, 0.2, 0.2, 1.0], perfilB: [0.797, 0.127, 0.076, 1.0]}, {k: '1ro Básico, Sección A (2025) · Vespertina|4to Diversificado - Perito Contador, Sección A (2025) · Sabado', seccionA: '1ro Básico, Sección A (2025) · Vespertina', seccionB: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', similitud: 0.9356, perfilA: [0.8, 0.08, 0.08, 1.0], perfilB: [0.6, 0.2, 0.2, 1.0]}, {k: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado|2do Básico, Sección A (2026) · Vespertina', seccionA: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', seccionB: '2do Básico, Sección A (2026) · Vespertina', similitud: 0.9257, perfilA: [0.6, 0.2, 0.2, 1.0], perfilB: [0.824, 0.098, 0.059, 1.0]}, {k: '1ro Primaria, Sección A (2025) · Matutina|4to Diversificado - Perito Contador, Sección A (2025) · Sabado', seccionA: '1ro Primaria, Sección A (2025) · Matutina', seccionB: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', similitud: 0.9004, perfilA: [0.867, 0.111, 0.022, 1.0], perfilB: [0.6, 0.2, 0.2, 1.0]}], exactas: ['seccionA', 'seccionB'], aprox: [], aprox4: ['similitud'], conjuntos: [], listas: ['perfilA', 'perfilB']} AS caso
CALL (caso) {
  CALL () {
    WITH ({hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', minSimilitud: 0.9}) AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo, toFloat(coalesce(p.minSimilitud, 0.95)) AS minSimilitud
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
        AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH s, count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias,
           count(DISTINCT e) AS activos,
           collect(DISTINCT i) AS inscripciones
      RETURN s, esperados, presentes, tardanzas, ausencias, activos, inscripciones
    }
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia {estado: 'APROBADA', movimiento: 'RESTA'})-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS negativas
    }
    WITH minSimilitud, collect({
           s: s,
           v: [1.0 * presentes / esperados, 1.0 * tardanzas / esperados, 1.0 * ausencias / esperados,
               CASE WHEN 1.0 * negativas / activos > 1 THEN 1.0 ELSE 1.0 * negativas / activos END]
         }) AS perfiles
    UNWIND perfiles AS x
    UNWIND perfiles AS y
    WITH minSimilitud, x, y
    WHERE x.s.idGradoSeccion < y.s.idGradoSeccion
    WITH x, y, vector.similarity.euclidean(x.v, y.v) AS similitud, minSimilitud
    WHERE similitud >= minSimilitud
    RETURN x.s.nombre AS seccionA, y.s.nombre AS seccionB,
           round(similitud, 4) AS similitud,
           [k IN x.v | round(k, 3)] AS perfilA,
           [k IN y.v | round(k, 3)] AS perfilB
    ORDER BY similitud DESC, seccionA, seccionB
    LIMIT toInteger(coalesce(({hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', minSimilitud: 0.9}).limite, 50))
  }
  RETURN collect({k: coalesce(toString(seccionA), 'null') + '|' + coalesce(toString(seccionB), 'null'), seccionA: seccionA, seccionB: seccionB, similitud: similitud, perfilA: perfilA, perfilB: perfilB}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_estudiantes_similares · patron_estudiantes_similares
// $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025, "idEstudiante": 2, "limite": 20}

WITH {orden: 136, caso: 'patron_estudiantes_similares · patron_estudiantes_similares', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, idEstudiante: 2, limite: 20}, esperadas: [{k: '7', estudianteReferencia: 'Bruno Méndez', idEstudiante: 7, codigoPersonal: 'E-07', estudiante: 'Gloria Ramírez', grupo: 'Institución', similitud: 0.9358, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [0.579, 0.211, 0.158, 0.158, 0.825]}, {k: '4', estudianteReferencia: 'Bruno Méndez', idEstudiante: 4, codigoPersonal: 'E-04', estudiante: 'Diego Soto', grupo: 'Institución', similitud: 0.9268, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [0.917, 0.083, 0.0, 0.0, 1.0]}, {k: '8', estudianteReferencia: 'Bruno Méndez', idEstudiante: 8, codigoPersonal: 'E-08', estudiante: 'Hugo Castro', grupo: 'Institución', similitud: 0.9268, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [0.833, 0.0, 0.083, 0.083, 1.0]}, {k: '3', estudianteReferencia: 'Bruno Méndez', idEstudiante: 3, codigoPersonal: 'E-03', estudiante: 'Carla Ruiz', grupo: 'Institución', similitud: 0.9245, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [0.722, 0.056, 0.222, 0.167, 0.925]}, {k: '5', estudianteReferencia: 'Bruno Méndez', idEstudiante: 5, codigoPersonal: 'E-05', estudiante: 'Elena Pérez', grupo: 'Institución', similitud: 0.9228, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [0.611, 0.278, 0.111, 0.0, 1.0]}, {k: '9', estudianteReferencia: 'Bruno Méndez', idEstudiante: 9, codigoPersonal: 'E-09', estudiante: 'Iris Morales Ruiz', grupo: 'Institución', similitud: 0.9221, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [0.6, 0.2, 0.2, 0.2, 0.994]}, {k: '1', estudianteReferencia: 'Bruno Méndez', idEstudiante: 1, codigoPersonal: 'E-01', estudiante: 'Ana López', grupo: 'Institución', similitud: 0.9004, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [1.0, 0.0, 0.0, 0.111, 0.981]}, {k: '6', estudianteReferencia: 'Bruno Méndez', idEstudiante: 6, codigoPersonal: 'E-06', estudiante: 'Fabio Gómez', grupo: 'Institución', similitud: 0.8778, perfilReferencia: [0.778, 0.222, 0.0, 0.167, 0.888], perfil: [1.0, 0.0, 0.0, 0.0, 1.0]}], exactas: ['estudianteReferencia', 'idEstudiante', 'codigoPersonal', 'estudiante', 'grupo'], aprox: [], aprox4: ['similitud'], conjuntos: [], listas: ['perfilReferencia', 'perfil']} AS caso
CALL (caso) {
  CALL () {
    WITH ({hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, idEstudiante: 2, limite: 20}) AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo, toInteger(p.idEstudiante) AS idReferencia
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH e, i, dj, b, a,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e,
           max(dj.fecha) AS ultimoDia,
           collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           collect(DISTINCT i) AS inscripciones,
           collect(DISTINCT b) AS bimestres,
           count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, inscripciones, bimestres,
             esperados, presentes, tardanzas, ausencias
    }
    // Incidencias aprobadas de la ventana (en las inscripciones de la ventana).
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia)-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE inc.estado = 'APROBADA'
        AND (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS incidencias,
             count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS negativas,
             count(CASE WHEN inc.movimiento = 'SUMA' THEN 1 END) AS positivas,
             count(CASE WHEN inc.clasificacion = 'GRAVE' THEN 1 END) AS graves,
             count(CASE WHEN inc.clasificacion = 'MODERADA' THEN 1 END) AS moderadas,
             count(CASE WHEN inc.clasificacion = 'MENOR' THEN 1 END) AS menores
    }
    // Punteo: promedio de los bimestres de la ventana (10 si no hay fila de
    // punteo); variación: último bimestre de la ventana menos el anterior, solo
    // si estuvo inscrito en el anterior.
    CALL (e, bimestres) {
      UNWIND bimestres AS bx
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
      WITH e, bx, coalesce(ax.punteoActual, 10.0) AS punteoBimestre
      WITH e, avg(punteoBimestre) AS punteoPromedio,
           collect({b: bx, p: punteoBimestre, orden: bx.anio * 10 + bx.unidad}) AS lista
      WITH e, punteoPromedio, reduce(m = lista[0], x IN lista | CASE WHEN x.orden > m.orden THEN x ELSE m END) AS ultimo
      WITH e, punteoPromedio, ultimo.b AS bUltimo, ultimo.p AS punteoUltimo
      OPTIONAL MATCH (bAnterior:Bimestre)-[:SIGUIENTE]->(bUltimo)
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(axAnterior:Actitudinal)-[:DEL_BIMESTRE]->(bAnterior)
      RETURN punteoPromedio AS punteo,
             CASE WHEN bAnterior IS NOT NULL AND EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bAnterior)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
                  THEN punteoUltimo - coalesce(axAnterior.punteoActual, 10.0) END AS variacion
    }
    WITH idReferencia, collect({
           e: e, grupo: grupoNombre,
           v: [1.0 * presentes / esperados, 1.0 * tardanzas / esperados, 1.0 * ausencias / esperados,
               CASE WHEN 1.0 * negativas / esperados > 1 THEN 1.0 ELSE 1.0 * negativas / esperados END,
               punteo / 10.0]
         }) AS perfiles
    WITH perfiles, [x IN perfiles WHERE x.e.idEstudiante = idReferencia][0] AS referencia
    WHERE referencia IS NOT NULL
    UNWIND perfiles AS x
    WITH referencia, x
    WHERE x.e <> referencia.e
    RETURN referencia.e.nombreCompleto AS estudianteReferencia,
           x.e.idEstudiante AS idEstudiante, x.e.codigoPersonal AS codigoPersonal, x.e.nombreCompleto AS estudiante,
           x.grupo AS grupo,
           round(vector.similarity.euclidean(referencia.v, x.v), 4) AS similitud,
           [k IN referencia.v | round(k, 3)] AS perfilReferencia,
           [k IN x.v | round(k, 3)] AS perfil
    ORDER BY similitud DESC, estudiante
    LIMIT toInteger(coalesce(({hoy: '2026-10-01', ahora: '06:00:00', anio: 2025, idEstudiante: 2, limite: 20}).limite, 10))
  }
  RETURN collect({k: coalesce(toString(idEstudiante), 'null'), estudianteReferencia: estudianteReferencia, idEstudiante: idEstudiante, codigoPersonal: codigoPersonal, estudiante: estudiante, grupo: grupo, similitud: similitud, perfilReferencia: perfilReferencia, perfil: perfil}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · patron_estudiantes_similares · patron_estudiantes_similares_2026
// $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026, "idEstudiante": 7, "idJornada": 2}

WITH {orden: 137, caso: 'patron_estudiantes_similares_2026 · patron_estudiantes_similares', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, idEstudiante: 7, idJornada: 2}, esperadas: [{k: '8', estudianteReferencia: 'Gloria Ramírez', idEstudiante: 8, codigoPersonal: 'E-08', estudiante: 'Hugo Castro', grupo: 'Institución', similitud: 0.8545, perfilReferencia: [0.588, 0.235, 0.176, 0.118, 0.913], perfil: [0.882, 0.059, 0.0, 0.0, 1.0]}, {k: '6', estudianteReferencia: 'Gloria Ramírez', idEstudiante: 6, codigoPersonal: 'E-06', estudiante: 'Fabio Gómez', grupo: 'Institución', similitud: 0.7904, perfilReferencia: [0.588, 0.235, 0.176, 0.118, 0.913], perfil: [1.0, 0.0, 0.0, 0.059, 0.988]}], exactas: ['estudianteReferencia', 'idEstudiante', 'codigoPersonal', 'estudiante', 'grupo'], aprox: [], aprox4: ['similitud'], conjuntos: [], listas: ['perfilReferencia', 'perfil']} AS caso
CALL (caso) {
  CALL () {
    WITH ({hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, idEstudiante: 7, idJornada: 2}) AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo, toInteger(p.idEstudiante) AS idReferencia
    CALL (p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, anioPeriodo) {
      // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
      MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
      WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
        AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
        AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
        AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
        AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
        AND (desde IS NULL OR s.anio >= desde.year)
        AND (hasta IS NULL OR s.anio <= hasta.year)
      OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
      WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
      MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
      WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
        AND (hasta IS NULL OR i.fechaInicio <= hasta)
      WITH *,
           CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
           CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
      MATCH (dj:DiaAcademico)
      WHERE dj.idJornada = j.idJornada
        AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
        AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
      MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
      WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
      OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
      WITH e, i, dj, b, a,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
             WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
             WHEN 'GRADO'      THEN g.clave
             WHEN 'NIVEL'      THEN n.codigo
             WHEN 'JORNADA'    THEN toString(j.idJornada)
             WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
             ELSE 'INSTITUCION' END AS grupo,
           CASE nivel
             WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
             WHEN 'SECCION'    THEN s.nombre
             WHEN 'GRADO'      THEN g.nombre
             WHEN 'NIVEL'      THEN n.nombre
             WHEN 'JORNADA'    THEN j.nombre
             WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
             ELSE 'Institución' END AS grupoNombre
      WITH e,
           max(dj.fecha) AS ultimoDia,
           collect({f: dj.fecha, g: grupo, n: grupoNombre}) AS dias,
           collect(DISTINCT i) AS inscripciones,
           collect(DISTINCT b) AS bimestres,
           count(*) AS esperados,
           count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
           count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
           count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
      WITH *, [x IN dias WHERE x.f = ultimoDia][0] AS ref
      RETURN e, ref.g AS grupo, ref.n AS grupoNombre, inscripciones, bimestres,
             esperados, presentes, tardanzas, ausencias
    }
    // Incidencias aprobadas de la ventana (en las inscripciones de la ventana).
    CALL (inscripciones, desde, hasta, idPeriodo) {
      UNWIND inscripciones AS ix
      OPTIONAL MATCH (ix)<-[:EN_INSCRIPCION]-(inc:Incidencia)-[:EN_DIA]->(dx:DiaJornada)-[:EN_BIMESTRE]->(bx:Bimestre)
      WHERE inc.estado = 'APROBADA'
        AND (desde IS NULL OR dx.fecha >= desde)
        AND (hasta IS NULL OR dx.fecha <= hasta)
        AND (idPeriodo IS NULL OR bx.idPeriodo = idPeriodo)
      RETURN count(inc) AS incidencias,
             count(CASE WHEN inc.movimiento = 'RESTA' THEN 1 END) AS negativas,
             count(CASE WHEN inc.movimiento = 'SUMA' THEN 1 END) AS positivas,
             count(CASE WHEN inc.clasificacion = 'GRAVE' THEN 1 END) AS graves,
             count(CASE WHEN inc.clasificacion = 'MODERADA' THEN 1 END) AS moderadas,
             count(CASE WHEN inc.clasificacion = 'MENOR' THEN 1 END) AS menores
    }
    // Punteo: promedio de los bimestres de la ventana (10 si no hay fila de
    // punteo); variación: último bimestre de la ventana menos el anterior, solo
    // si estuvo inscrito en el anterior.
    CALL (e, bimestres) {
      UNWIND bimestres AS bx
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(ax:Actitudinal)-[:DEL_BIMESTRE]->(bx)
      WITH e, bx, coalesce(ax.punteoActual, 10.0) AS punteoBimestre
      WITH e, avg(punteoBimestre) AS punteoPromedio,
           collect({b: bx, p: punteoBimestre, orden: bx.anio * 10 + bx.unidad}) AS lista
      WITH e, punteoPromedio, reduce(m = lista[0], x IN lista | CASE WHEN x.orden > m.orden THEN x ELSE m END) AS ultimo
      WITH e, punteoPromedio, ultimo.b AS bUltimo, ultimo.p AS punteoUltimo
      OPTIONAL MATCH (bAnterior:Bimestre)-[:SIGUIENTE]->(bUltimo)
      OPTIONAL MATCH (e)-[:TIENE_ACTITUDINAL]->(axAnterior:Actitudinal)-[:DEL_BIMESTRE]->(bAnterior)
      RETURN punteoPromedio AS punteo,
             CASE WHEN bAnterior IS NOT NULL AND EXISTS { MATCH (e)-[:TIENE_INSCRIPCION]->(im:Inscripcion)-[:EN_SECCION]->(:Seccion)-[:EN_JORNADA]->(:Jornada)-[:TIENE_DIA]->(dm:DiaAcademico)-[:EN_BIMESTRE]->(bAnterior)
                        WHERE dm.fecha >= im.fechaInicio AND dm.fecha <= im.fechaFinEfectiva }
                  THEN punteoUltimo - coalesce(axAnterior.punteoActual, 10.0) END AS variacion
    }
    WITH idReferencia, collect({
           e: e, grupo: grupoNombre,
           v: [1.0 * presentes / esperados, 1.0 * tardanzas / esperados, 1.0 * ausencias / esperados,
               CASE WHEN 1.0 * negativas / esperados > 1 THEN 1.0 ELSE 1.0 * negativas / esperados END,
               punteo / 10.0]
         }) AS perfiles
    WITH perfiles, [x IN perfiles WHERE x.e.idEstudiante = idReferencia][0] AS referencia
    WHERE referencia IS NOT NULL
    UNWIND perfiles AS x
    WITH referencia, x
    WHERE x.e <> referencia.e
    RETURN referencia.e.nombreCompleto AS estudianteReferencia,
           x.e.idEstudiante AS idEstudiante, x.e.codigoPersonal AS codigoPersonal, x.e.nombreCompleto AS estudiante,
           x.grupo AS grupo,
           round(vector.similarity.euclidean(referencia.v, x.v), 4) AS similitud,
           [k IN referencia.v | round(k, 3)] AS perfilReferencia,
           [k IN x.v | round(k, 3)] AS perfil
    ORDER BY similitud DESC, estudiante
    LIMIT toInteger(coalesce(({hoy: '2026-10-01', ahora: '06:00:00', anio: 2026, idEstudiante: 7, idJornada: 2}).limite, 10))
  }
  RETURN collect({k: coalesce(toString(idEstudiante), 'null'), estudianteReferencia: estudianteReferencia, idEstudiante: idEstudiante, codigoPersonal: codigoPersonal, estudiante: estudiante, grupo: grupo, similitud: similitud, perfilReferencia: perfilReferencia, perfil: perfil}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · calidad_cobertura · 2 casos
//   calidad_cobertura_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   calidad_cobertura_2026: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026}

UNWIND [
  {orden: 138, caso: 'calidad_cobertura_2025 · calidad_cobertura', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '2025-03-31|1ro Básico, Sección A (2025) · Vespertina', fecha: '2025-03-31', jornada: 'Vespertina', seccion: '1ro Básico, Sección A (2025) · Vespertina', registrosEsperados: 3, registrosRealizados: 1, faltantes: 2, pctCobertura: 33.33, cierreEjecutado: false}], exactas: ['fecha', 'jornada', 'seccion', 'registrosEsperados', 'registrosRealizados', 'faltantes', 'cierreEjecutado'], aprox: ['pctCobertura'], aprox4: [], conjuntos: [], listas: []},
  {orden: 139, caso: 'calidad_cobertura_2026 · calidad_cobertura', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026}, esperadas: [{k: '2026-09-30|2do Básico, Sección A (2026) · Vespertina', fecha: '2026-09-30', jornada: 'Vespertina', seccion: '2do Básico, Sección A (2026) · Vespertina', registrosEsperados: 3, registrosRealizados: 2, faltantes: 1, pctCobertura: 66.67, cierreEjecutado: false}], exactas: ['fecha', 'jornada', 'seccion', 'registrosEsperados', 'registrosRealizados', 'faltantes', 'cierreEjecutado'], aprox: ['pctCobertura'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
    MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
    WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
      AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
      AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
      AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
      AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
      AND (desde IS NULL OR s.anio >= desde.year)
      AND (hasta IS NULL OR s.anio <= hasta.year)
    OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
    WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
    MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
    WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
      AND (hasta IS NULL OR i.fechaInicio <= hasta)
      AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
    WITH *,
         CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
         CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
    MATCH (dj:DiaAcademico)
    WHERE dj.idJornada = j.idJornada
      AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
      AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
    MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
    WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
    OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
    WITH j, s, dj, count(*) AS esperados, count(a) AS realizados
    WHERE realizados < esperados
    RETURN toString(dj.fecha) AS fecha, j.nombre AS jornada, s.nombre AS seccion,
           esperados AS registrosEsperados, realizados AS registrosRealizados,
           esperados - realizados AS faltantes,
           round(100.0 * realizados / esperados, 2) AS pctCobertura,
           dj.cerrado AS cierreEjecutado
    ORDER BY fecha, jornada, seccion
  }
  RETURN collect({k: coalesce(toString(fecha), 'null') + '|' + coalesce(toString(seccion), 'null'), fecha: fecha, jornada: jornada, seccion: seccion, registrosEsperados: registrosEsperados, registrosRealizados: registrosRealizados, faltantes: faltantes, pctCobertura: pctCobertura, cierreEjecutado: cierreEjecutado}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · calidad_sin_capturas · 2 casos
//   calidad_sin_capturas_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   calidad_sin_capturas_2026: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2026}

UNWIND [
  {orden: 140, caso: 'calidad_sin_capturas_2025 · calidad_sin_capturas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: '2025-03-27|1ro Primaria, Sección B (2025) · Matutina', fecha: '2025-03-27', jornada: 'Matutina', seccion: '1ro Primaria, Sección B (2025) · Matutina', estudiantes: 2, capturasEnLaJornada: 2}], exactas: ['fecha', 'jornada', 'seccion', 'estudiantes', 'capturasEnLaJornada'], aprox: [], aprox4: [], conjuntos: [], listas: []},
  {orden: 141, caso: 'calidad_sin_capturas_2026 · calidad_sin_capturas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2026}, esperadas: [], exactas: [], aprox: [], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
    MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
    WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
      AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
      AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
      AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
      AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
      AND (desde IS NULL OR s.anio >= desde.year)
      AND (hasta IS NULL OR s.anio <= hasta.year)
    OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
    WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
    MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
    WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
      AND (hasta IS NULL OR i.fechaInicio <= hasta)
      AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
    WITH *,
         CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
         CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
    MATCH (dj:DiaAcademico)
    WHERE dj.idJornada = j.idJornada
      AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
      AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
    MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
    WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
    OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
    WITH j, dj, s,
         count(*) AS esperados,
         count(CASE WHEN a.metodo IN ['QR', 'MANUAL'] THEN 1 END) AS capturas,
         count(CASE WHEN a.metodo = 'SISTEMA' THEN 1 END) AS automaticas
    WITH j, dj,
         collect({s: s, esperados: esperados, capturas: capturas, automaticas: automaticas}) AS secciones,
         sum(capturas) AS capturasJornada
    UNWIND secciones AS x
    WITH j, dj, x, capturasJornada
    WHERE x.capturas = 0 AND x.automaticas = x.esperados AND capturasJornada > 0
    RETURN toString(dj.fecha) AS fecha, j.nombre AS jornada, x.s.nombre AS seccion,
           x.esperados AS estudiantes, capturasJornada AS capturasEnLaJornada
    ORDER BY fecha, jornada, seccion
  }
  RETURN collect({k: coalesce(toString(fecha), 'null') + '|' + coalesce(toString(seccion), 'null'), fecha: fecha, jornada: jornada, seccion: seccion, estudiantes: estudiantes, capturasEnLaJornada: capturasEnLaJornada}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// Métricas · calidad_dias_sin_cierre · 2 casos
//   calidad_dias_sin_cierre: $p = {"hoy": "2026-10-01", "ahora": "06:00:00"}
//   calidad_dias_sin_cierre_vespertina_2026: $p = {"hoy": "2026-10-03", "idJornada": 2, "desde": "2026-01-01"}

UNWIND [
  {orden: 142, caso: 'calidad_dias_sin_cierre · calidad_dias_sin_cierre', p: {hoy: '2026-10-01', ahora: '06:00:00'}, esperadas: [{k: '2025-03-31|Vespertina', fecha: '2025-03-31', jornada: 'Vespertina', registrosExistentes: 1}, {k: '2026-09-30|Vespertina', fecha: '2026-09-30', jornada: 'Vespertina', registrosExistentes: 2}], exactas: ['fecha', 'jornada', 'registrosExistentes'], aprox: [], aprox4: [], conjuntos: [], listas: []},
  {orden: 143, caso: 'calidad_dias_sin_cierre_vespertina_2026 · calidad_dias_sin_cierre', p: {hoy: '2026-10-03', idJornada: 2, desde: '2026-01-01'}, esperadas: [{k: '2026-09-30|Vespertina', fecha: '2026-09-30', jornada: 'Vespertina', registrosExistentes: 2}, {k: '2026-10-01|Vespertina', fecha: '2026-10-01', jornada: 'Vespertina', registrosExistentes: 0}, {k: '2026-10-02|Vespertina', fecha: '2026-10-02', jornada: 'Vespertina', registrosExistentes: 0}], exactas: ['fecha', 'jornada', 'registrosExistentes'], aprox: [], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         date(p.desde) AS desde,
         date(p.hasta) AS hasta
    MATCH (j:Jornada)-[:TIENE_DIA]->(d:DiaAcademico)
    WHERE d.fecha < hoy AND NOT d.cerrado
      AND (desde IS NULL OR d.fecha >= desde)
      AND (hasta IS NULL OR d.fecha <= hasta)
      AND (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
    RETURN toString(d.fecha) AS fecha, j.nombre AS jornada,
           COUNT { (d)<-[:EN_DIA]-(:Asistencia) } AS registrosExistentes
    ORDER BY fecha, jornada
  }
  RETURN collect({k: coalesce(toString(fecha), 'null') + '|' + coalesce(toString(jornada), 'null'), fecha: fecha, jornada: jornada, registrosExistentes: registrosExistentes}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// 7. Regla nueva: una justificación aprobada deja la asistencia en PRESENTE
//    Los datos de arriba se tomaron antes de esa regla (las justificadas
//    quedaban AUSENTE o TARDE). Aquí se envían las 4 asistencias justificadas
//    como las manda ahora MySQL después de sp_resolver_justificacion
//    (PRESENTE, corregidas; si era ausencia, con la hora de inicio de la
//    jornada y método MANUAL), con la misma sentencia 'asistencias' del
//    sincronizador, y se revisan el grafo y asistencia_metricas.

// regla nueva · asistencias (4 filas)

CALL () {
  UNWIND [{idAsistencia: 24, idEstudiante: 7, idHistorial: 7, clave: '7|2025-03-06', claveDia: '2|2025-03-06', fecha: '2025-03-06', hora: '13:00:00', estado: 'PRESENTE', metodo: 'MANUAL', corregida: 1, fechaCambio: '2026-10-02 01:09:10'}, {idAsistencia: 34, idEstudiante: 2, idHistorial: 2, clave: '2|2025-03-10', claveDia: '1|2025-03-10', fecha: '2025-03-10', hora: '07:25:00', estado: 'PRESENTE', metodo: 'QR', corregida: 1, fechaCambio: '2026-10-02 01:09:10'}, {idAsistencia: 83, idEstudiante: 3, idHistorial: 10, clave: '3|2025-03-18', claveDia: '1|2025-03-18', fecha: '2025-03-18', hora: '07:00:00', estado: 'PRESENTE', metodo: 'MANUAL', corregida: 1, fechaCambio: '2026-10-02 01:09:10'}, {idAsistencia: 160, idEstudiante: 3, idHistorial: 13, clave: '3|2026-09-09', claveDia: '1|2026-09-09', fecha: '2026-09-09', hora: '07:00:00', estado: 'PRESENTE', metodo: 'MANUAL', corregida: 1, fechaCambio: '2026-10-02 01:09:10'}] AS r
  MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
  MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
  MATCH (d:DiaJornada {clave: r.claveDia})
  MATCH (es:EstadoAsistencia {codigo: r.estado})
  MERGE (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
  SET a.clave = r.clave,
      a.fecha = date(r.fecha),
      a.hora = localtime(r.hora),
      a.estado = r.estado,
      a.metodo = r.metodo,
      a.corregida = (toInteger(r.corregida) = 1),
      a.justificada = coalesce(a.justificada, false)
  MERGE (e)-[:TIENE_ASISTENCIA]->(a)
  MERGE (a)-[:EN_INSCRIPCION]->(i)
  MERGE (a)-[:EN_DIA]->(d)
  WITH a, es
  // Una corrección puede cambiar el estado: se reemplaza la relación.
  CALL (a, es) {
    OPTIONAL MATCH (a)-[x:CON_ESTADO]->(otro:EstadoAsistencia)
    WHERE otro <> es
    DELETE x
  }
  MERGE (a)-[:CON_ESTADO]->(es)
  WITH count(a) AS aplicadas
  RETURN 4 AS recibidas, aplicadas
}
CREATE (:PruebaResultado {orden: 144, grupo: 'carga', caso: 'regla nueva · asistencias (4 filas)',
                         ok: recibidas = aplicadas, filas: aplicadas, esperadas: recibidas,
                         diferencias: CASE WHEN recibidas = aplicadas THEN [] ELSE ['aplicadas ' + toString(aplicadas) + ' de ' + toString(recibidas)] END});

MATCH (a:Asistencia)
WITH count(CASE WHEN a.justificada THEN 1 END) AS justificadas,
     count(CASE WHEN a.justificada AND a.estado <> 'PRESENTE' THEN 1 END) AS fuera
CREATE (:PruebaResultado {orden: 145, grupo: 'regla', caso: 'toda asistencia justificada está en PRESENTE (4 justificadas)',
                         ok: justificadas = 4 AND fuera = 0, filas: fuera, esperadas: 0,
                         diferencias: CASE WHEN justificadas = 4 AND fuera = 0 THEN []
                                      ELSE ['justificadas ' + toString(justificadas) + ', fuera de PRESENTE ' + toString(fuera)] END});

MATCH (x:Asistencia)
WITH count(x) AS total
MATCH (a:Asistencia)
WHERE a.idAsistencia IN [24, 34, 83, 160]
WITH total, a,
     COUNT { (a)-[:CON_ESTADO]->() } AS relaciones,
     COUNT { (a)-[:CON_ESTADO]->(:EstadoAsistencia {codigo: 'PRESENTE'}) } AS aPresente
WITH total, count(a) AS encontradas,
     collect(CASE WHEN a.estado = 'PRESENTE' AND a.corregida AND relaciones = 1 AND aPresente = 1 THEN null
                  ELSE toString(a.idAsistencia) END) AS mal
CREATE (:PruebaResultado {orden: 146, grupo: 'regla', caso: 'las 4 quedan PRESENTE con una sola CON_ESTADO y siguen 270 asistencias',
                         ok: encontradas = 4 AND size(mal) = 0 AND total = 270, filas: total, esperadas: 270,
                         diferencias: [x IN mal | 'asistencia ' + x + ' mal actualizada']
                                      + CASE WHEN total = 270 THEN [] ELSE ['hay ' + toString(total) + ' asistencias'] END});

// Métricas · asistencia_metricas con la regla nueva · 4 casos
//   regla_anual_institucion_2025: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "anio": 2025}
//   regla_estudiante_dos_anios: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31", "idEstudiante": 3, "nivel": "ESTUDIANTE", "agrupacion": "ANIO"}
//   regla_dos_anios_seccion: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-01-01", "hasta": "2026-12-31", "nivel": "SECCION", "agrupacion": "ANIO"}
//   regla_vespertina_dia: $p = {"hoy": "2026-10-01", "ahora": "06:00:00", "desde": "2025-03-01", "hasta": "2025-03-31", "idJornada": 2, "nivel": "ESTUDIANTE", "agrupacion": "DIA"}

UNWIND [
  {orden: 147, caso: 'regla_anual_institucion_2025 · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', anio: 2025}, esperadas: [{k: 'INSTITUCION|TOTAL', grupo: 'INSTITUCION', grupoNombre: 'Institución', periodo: 'TOTAL', diasAcademicos: 25, estudiantesActivos: 9, registrosEsperados: 139, registrosRealizados: 137, sinRegistro: 2, presentes: 113, tardanzas: 15, ausencias: 9, presentesPorJustificacion: 3, ausenciasAutomaticas: 9, pctAsistencia: 81.29, pctTardanza: 10.79, pctAusencia: 6.47, pctPuntualidad: 88.28, pctCobertura: 98.56, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.67}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 148, caso: 'regla_estudiante_dos_anios · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', idEstudiante: 3, nivel: 'ESTUDIANTE', agrupacion: 'ANIO'}, esperadas: [{k: '3|2025', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', periodo: '2025', diasAcademicos: 18, estudiantesActivos: 1, registrosEsperados: 18, registrosRealizados: 18, sinRegistro: 0, presentes: 14, tardanzas: 1, ausencias: 3, presentesPorJustificacion: 1, ausenciasAutomaticas: 3, pctAsistencia: 77.78, pctTardanza: 5.56, pctAusencia: 16.67, pctPuntualidad: 93.33, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 3.0, promedioTardanzasPorEstudiante: 1.0}, {k: '3|2026', grupo: '3', grupoNombre: 'Carla Ruiz (E-03)', periodo: '2026', diasAcademicos: 17, estudiantesActivos: 1, registrosEsperados: 17, registrosRealizados: 17, sinRegistro: 0, presentes: 15, tardanzas: 0, ausencias: 2, presentesPorJustificacion: 1, ausenciasAutomaticas: 2, pctAsistencia: 88.24, pctTardanza: 0.0, pctAusencia: 11.76, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 2.0, promedioTardanzasPorEstudiante: 0.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 149, caso: 'regla_dos_anios_seccion · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-01-01', hasta: '2026-12-31', nivel: 'SECCION', agrupacion: 'ANIO'}, esperadas: [{k: '3|2025', grupo: '3', grupoNombre: '1ro Básico, Sección A (2025) · Vespertina', periodo: '2025', diasAcademicos: 19, estudiantesActivos: 3, registrosEsperados: 50, registrosRealizados: 48, sinRegistro: 2, presentes: 41, tardanzas: 4, ausencias: 3, presentesPorJustificacion: 1, ausenciasAutomaticas: 3, pctAsistencia: 82.0, pctTardanza: 8.0, pctAusencia: 6.0, pctPuntualidad: 91.11, pctCobertura: 96.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.33}, {k: '1|2025', grupo: '1', grupoNombre: '1ro Primaria, Sección A (2025) · Matutina', periodo: '2025', diasAcademicos: 18, estudiantesActivos: 3, registrosEsperados: 45, registrosRealizados: 45, sinRegistro: 0, presentes: 40, tardanzas: 4, ausencias: 1, presentesPorJustificacion: 1, ausenciasAutomaticas: 1, pctAsistencia: 88.89, pctTardanza: 8.89, pctAusencia: 2.22, pctPuntualidad: 90.91, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.33, promedioTardanzasPorEstudiante: 1.33}, {k: '2|2025', grupo: '2', grupoNombre: '1ro Primaria, Sección B (2025) · Matutina', periodo: '2025', diasAcademicos: 18, estudiantesActivos: 3, registrosEsperados: 39, registrosRealizados: 39, sinRegistro: 0, presentes: 29, tardanzas: 6, ausencias: 4, presentesPorJustificacion: 1, ausenciasAutomaticas: 4, pctAsistencia: 74.36, pctTardanza: 15.38, pctAusencia: 10.26, pctPuntualidad: 82.86, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.33, promedioTardanzasPorEstudiante: 2.0}, {k: '4|2025', grupo: '4', grupoNombre: '4to Diversificado - Perito Contador, Sección A (2025) · Sabado', periodo: '2025', diasAcademicos: 5, estudiantesActivos: 1, registrosEsperados: 5, registrosRealizados: 5, sinRegistro: 0, presentes: 3, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 60.0, pctTardanza: 20.0, pctAusencia: 20.0, pctPuntualidad: 75.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.0}, {k: '6|2026', grupo: '6', grupoNombre: '2do Básico, Sección A (2026) · Vespertina', periodo: '2026', diasAcademicos: 17, estudiantesActivos: 3, registrosEsperados: 51, registrosRealizados: 50, sinRegistro: 1, presentes: 42, tardanzas: 5, ausencias: 3, presentesPorJustificacion: 0, ausenciasAutomaticas: 3, pctAsistencia: 82.35, pctTardanza: 9.8, pctAusencia: 5.88, pctPuntualidad: 89.36, pctCobertura: 98.04, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.67}, {k: '5|2026', grupo: '5', grupoNombre: '2do Primaria, Sección A (2026) · Matutina', periodo: '2026', diasAcademicos: 17, estudiantesActivos: 5, registrosEsperados: 79, registrosRealizados: 79, sinRegistro: 0, presentes: 64, tardanzas: 10, ausencias: 5, presentesPorJustificacion: 1, ausenciasAutomaticas: 5, pctAsistencia: 81.01, pctTardanza: 12.66, pctAusencia: 6.33, pctPuntualidad: 86.49, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 2.0}, {k: '7|2026', grupo: '7', grupoNombre: '5to Diversificado - Perito Contador, Sección A (2026) · Sabado', periodo: '2026', diasAcademicos: 4, estudiantesActivos: 1, registrosEsperados: 4, registrosRealizados: 4, sinRegistro: 0, presentes: 2, tardanzas: 1, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 50.0, pctTardanza: 25.0, pctAusencia: 25.0, pctPuntualidad: 66.67, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 1.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []},
  {orden: 150, caso: 'regla_vespertina_dia · asistencia_metricas', p: {hoy: '2026-10-01', ahora: '06:00:00', desde: '2025-03-01', hasta: '2025-03-31', idJornada: 2, nivel: 'ESTUDIANTE', agrupacion: 'DIA'}, esperadas: [{k: '6|2025-03-03', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-03', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-03', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-03', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-04', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-04', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-04', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-04', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 0.0, pctTardanza: 100.0, pctAusencia: 0.0, pctPuntualidad: 0.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '6|2025-03-05', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-05', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-05', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-05', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-06', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-06', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-06', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-06', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 1, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-07', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-07', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-07', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-07', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-10', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-10', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-10', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-10', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-11', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-11', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-11', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-11', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 0.0, pctTardanza: 100.0, pctAusencia: 0.0, pctPuntualidad: 0.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '6|2025-03-12', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-12', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-12', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-12', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-12', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-12', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-14', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-14', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-14', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-14', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-14', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-14', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-17', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-17', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-17', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-17', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-17', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-17', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-18', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-18', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-18', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-18', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 0.0, pctTardanza: 100.0, pctAusencia: 0.0, pctPuntualidad: 0.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '8|2025-03-18', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-18', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 100.0, pctPuntualidad: null, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-19', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-19', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-19', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-19', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-19', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-19', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-20', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-20', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-20', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-20', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 100.0, pctPuntualidad: null, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-20', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-20', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-24', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-24', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-24', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-24', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-24', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-24', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-25', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-25', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-25', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-25', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 1, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 0.0, pctTardanza: 100.0, pctAusencia: 0.0, pctPuntualidad: 0.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 1.0}, {k: '8|2025-03-25', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-25', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-26', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-26', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-26', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-26', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-26', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-26', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-27', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-27', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-27', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-27', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 0, tardanzas: 0, ausencias: 1, presentesPorJustificacion: 0, ausenciasAutomaticas: 1, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 100.0, pctPuntualidad: null, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 1.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-27', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-27', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-28', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-28', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-28', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-28', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-28', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-28', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '6|2025-03-31', grupo: '6', grupoNombre: 'Fabio Gómez (E-06)', periodo: '2025-03-31', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 1, sinRegistro: 0, presentes: 1, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 100.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: 100.0, pctCobertura: 100.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '7|2025-03-31', grupo: '7', grupoNombre: 'Gloria Ramírez (E-07)', periodo: '2025-03-31', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 0, sinRegistro: 1, presentes: 0, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: null, pctCobertura: 0.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}, {k: '8|2025-03-31', grupo: '8', grupoNombre: 'Hugo Castro (E-08)', periodo: '2025-03-31', diasAcademicos: 1, estudiantesActivos: 1, registrosEsperados: 1, registrosRealizados: 0, sinRegistro: 1, presentes: 0, tardanzas: 0, ausencias: 0, presentesPorJustificacion: 0, ausenciasAutomaticas: 0, pctAsistencia: 0.0, pctTardanza: 0.0, pctAusencia: 0.0, pctPuntualidad: null, pctCobertura: 0.0, promedioAusenciasPorEstudiante: 0.0, promedioTardanzasPorEstudiante: 0.0}], exactas: ['grupo', 'grupoNombre', 'periodo', 'diasAcademicos', 'estudiantesActivos', 'registrosEsperados', 'registrosRealizados', 'sinRegistro', 'presentes', 'tardanzas', 'ausencias', 'presentesPorJustificacion', 'ausenciasAutomaticas'], aprox: ['pctAsistencia', 'pctTardanza', 'pctAusencia', 'pctPuntualidad', 'pctCobertura', 'promedioAusenciasPorEstudiante', 'promedioTardanzasPorEstudiante'], aprox4: [], conjuntos: [], listas: []}
] AS caso
CALL (caso) {
  CALL (caso) {
    WITH caso.p AS p
    WITH p,
         coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
         coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
         coalesce(p.nivel, 'INSTITUCION') AS nivel,
         coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
         coalesce(p.incluirDiaEnCurso, false) AS enCurso,
         toInteger(p.idPeriodo) AS idPeriodo,
         p.movimiento AS movimiento
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento,
         coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
         coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                      ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
    OPTIONAL MATCH (bp:Bimestre {idPeriodo: idPeriodo})
    WITH p, hoy, ahora, nivel, agrupacion, enCurso, idPeriodo, movimiento, desde, hasta, bp.anio AS anioPeriodo
    // Obligaciones: (inscripción, día académico) dentro de la ventana y ya terminados.
    MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
    WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
      AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
      AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
      AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
      AND (anioPeriodo IS NULL OR s.anio = anioPeriodo)
      AND (desde IS NULL OR s.anio >= desde.year)
      AND (hasta IS NULL OR s.anio <= hasta.year)
    OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
    WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
    MATCH (s)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
    WHERE (desde IS NULL OR i.fechaFinEfectiva >= desde)
      AND (hasta IS NULL OR i.fechaInicio <= hasta)
      AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
    WITH *,
         CASE WHEN desde IS NOT NULL AND desde > i.fechaInicio THEN desde ELSE i.fechaInicio END AS obligDesde,
         CASE WHEN hasta IS NOT NULL AND hasta < i.fechaFinEfectiva THEN hasta ELSE i.fechaFinEfectiva END AS obligHasta
    MATCH (dj:DiaAcademico)
    WHERE dj.idJornada = j.idJornada
      AND dj.fecha >= obligDesde AND dj.fecha <= obligHasta
      AND (dj.fecha < hoy OR (dj.fecha = hoy AND (enCurso OR ahora >= j.horaFin)))
    MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
    WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
    WITH *,
         CASE nivel
           WHEN 'ESTUDIANTE' THEN toString(e.idEstudiante)
           WHEN 'SECCION'    THEN toString(s.idGradoSeccion)
           WHEN 'GRADO'      THEN g.clave
           WHEN 'NIVEL'      THEN n.codigo
           WHEN 'JORNADA'    THEN toString(j.idJornada)
           WHEN 'CARRERA'    THEN coalesce(toString(c.idCarrera), 'SIN_CARRERA')
           ELSE 'INSTITUCION' END AS grupo,
         CASE nivel
           WHEN 'ESTUDIANTE' THEN e.nombreCompleto + ' (' + e.codigoPersonal + ')'
           WHEN 'SECCION'    THEN s.nombre
           WHEN 'GRADO'      THEN g.nombre
           WHEN 'NIVEL'      THEN n.nombre
           WHEN 'JORNADA'    THEN j.nombre
           WHEN 'CARRERA'    THEN coalesce(c.nombre, 'Sin carrera')
           ELSE 'Institución' END AS grupoNombre,
         CASE agrupacion
           WHEN 'DIA'      THEN toString(dj.fecha)
           WHEN 'SEMANA'   THEN toString(dj.semana)
           WHEN 'MES'      THEN substring(toString(dj.fecha), 0, 7)
           WHEN 'BIMESTRE' THEN b.clave
           WHEN 'ANIO'     THEN toString(b.anio)
           ELSE 'TOTAL' END AS periodo
    // Registro del estudiante ese día (clave natural idEstudiante|fecha).
    OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
    WITH grupo, grupoNombre, periodo,
         count(*) AS esperados,
         count(a) AS realizados,
         count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
         count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
         count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias,
         // una justificación aprobada deja la asistencia en PRESENTE (ya está en presentes)
         count(CASE WHEN a.estado = 'PRESENTE' AND a.justificada THEN 1 END) AS presentesPorJustificacion,
         count(CASE WHEN a.metodo = 'SISTEMA' THEN 1 END) AS ausenciasAutomaticas,
         count(DISTINCT e) AS estudiantesActivos,
         count(DISTINCT dj.fecha) AS diasAcademicos
    RETURN grupo, grupoNombre, periodo, diasAcademicos, estudiantesActivos,
           esperados AS registrosEsperados,
           realizados AS registrosRealizados,
           esperados - realizados AS sinRegistro,
           presentes, tardanzas, ausencias,
           presentesPorJustificacion, ausenciasAutomaticas,
           round(100.0 * presentes / esperados, 2) AS pctAsistencia,
           round(100.0 * tardanzas / esperados, 2) AS pctTardanza,
           round(100.0 * ausencias / esperados, 2) AS pctAusencia,
           CASE WHEN presentes + tardanzas = 0 THEN null
                ELSE round(100.0 * presentes / (presentes + tardanzas), 2) END AS pctPuntualidad,
           round(100.0 * realizados / esperados, 2) AS pctCobertura,
           round(1.0 * ausencias / estudiantesActivos, 2) AS promedioAusenciasPorEstudiante,
           round(1.0 * tardanzas / estudiantesActivos, 2) AS promedioTardanzasPorEstudiante
    ORDER BY periodo, grupoNombre, grupo
  }
  RETURN collect({k: coalesce(toString(grupo), 'null') + '|' + coalesce(toString(periodo), 'null'), grupo: grupo, grupoNombre: grupoNombre, periodo: periodo, diasAcademicos: diasAcademicos, estudiantesActivos: estudiantesActivos, registrosEsperados: registrosEsperados, registrosRealizados: registrosRealizados, sinRegistro: sinRegistro, presentes: presentes, tardanzas: tardanzas, ausencias: ausencias, presentesPorJustificacion: presentesPorJustificacion, ausenciasAutomaticas: ausenciasAutomaticas, pctAsistencia: pctAsistencia, pctTardanza: pctTardanza, pctAusencia: pctAusencia, pctPuntualidad: pctPuntualidad, pctCobertura: pctCobertura, promedioAusenciasPorEstudiante: promedioAusenciasPorEstudiante, promedioTardanzasPorEstudiante: promedioTardanzasPorEstudiante}) AS filas
}
WITH caso, filas, caso.esperadas AS esperadas
WITH caso, filas, esperadas,
     [xe IN esperadas WHERE size([fo IN filas WHERE fo.k = xe.k]) <> 1 |
        xe.k + ': ' + toString(size([fo IN filas WHERE fo.k = xe.k])) + ' filas obtenidas'] +
     [fo IN filas WHERE NOT fo.k IN [xe IN esperadas | xe.k] | fo.k + ': fila no esperada'] AS difFilas,
     reduce(acc = [], xe IN esperadas | acc + reduce(acc2 = [], fo IN [g IN filas WHERE g.k = xe.k] | acc2
        + [col IN caso.exactas WHERE NOT coalesce(fo[col] = xe[col], fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.aprox4 WHERE NOT coalesce(abs(toFloatOrNull(fo[col]) - xe[col]) <= 0.0011, fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.conjuntos WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(v IN xe[col] WHERE v IN fo[col]), fo[col] IS NULL AND xe[col] IS NULL) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
        + [col IN caso.listas WHERE NOT coalesce(size(fo[col]) = size(xe[col]) AND all(i IN range(0, size(xe[col]) - 1) WHERE abs(fo[col][i] - xe[col][i]) <= 0.0011), false) | xe.k + ' · ' + col + ': esperado ' + coalesce(toStringOrNull(xe[col]), '[...]') + ', obtenido ' + coalesce(toStringOrNull(fo[col]), '[...]')]
     )) AS difValores
CREATE (:PruebaResultado {orden: caso.orden, grupo: 'metricas', caso: caso.caso,
                         ok: size(difFilas) + size(difValores) = 0, filas: size(filas), esperadas: size(esperadas),
                         diferencias: (difFilas + difValores)[0..20]});

// 8. Resumen y detalle

MATCH (r:PruebaResultado)
WITH collect(r) AS rs
RETURN 150 AS pruebasEsperadas,
       size(rs) AS pruebasEjecutadas,
       size([r IN rs WHERE r.ok]) AS correctas,
       size([r IN rs WHERE NOT r.ok]) AS fallidas,
       CASE WHEN size(rs) = 150 AND all(r IN rs WHERE r.ok) THEN 'TODAS LAS PRUEBAS PASARON'
            ELSE 'HAY PRUEBAS FALLIDAS O FALTANTES: revise el detalle' END AS resultado;

MATCH (r:PruebaResultado)
RETURN r.orden AS orden, r.grupo AS grupo, r.caso AS caso, r.ok AS ok,
       r.filas AS filas, r.esperadas AS esperadas, r.diferencias AS diferencias
ORDER BY r.ok, r.orden;

// Para borrar todo al terminar (solo en la base de pruebas):
//     MATCH (n) CALL (n) { DETACH DELETE n } IN TRANSACTIONS OF 1000 ROWS;
