// esquema de asistencia
// mysql es la fuente principal
// 1. claves unicas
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
// un registro por estudiante y dia
CREATE CONSTRAINT asistencia_estudiante_dia IF NOT EXISTS FOR (n:Asistencia) REQUIRE n.clave IS UNIQUE;
CREATE CONSTRAINT estado_asistencia_unico IF NOT EXISTS FOR (n:EstadoAsistencia) REQUIRE n.codigo IS UNIQUE;
CREATE CONSTRAINT actitudinal_unico IF NOT EXISTS FOR (n:Actitudinal) REQUIRE n.clave IS UNIQUE;
CREATE CONSTRAINT incidencia_unica IF NOT EXISTS FOR (n:Incidencia) REQUIRE n.idSolicitud IS UNIQUE;
CREATE CONSTRAINT suspension_unica IF NOT EXISTS FOR (n:Suspension) REQUIRE n.idSuspension IS UNIQUE;
CREATE CONSTRAINT categoria_unica IF NOT EXISTS FOR (n:Categoria) REQUIRE n.idCategoria IS UNIQUE;
CREATE CONSTRAINT clasificacion_unica IF NOT EXISTS FOR (n:Clasificacion) REQUIRE n.codigo IS UNIQUE;
CREATE CONSTRAINT movimiento_unico IF NOT EXISTS FOR (n:Movimiento) REQUIRE n.codigo IS UNIQUE;
CREATE CONSTRAINT sincronizacion_unica IF NOT EXISTS FOR (n:Sincronizacion) REQUIRE n.paso IS UNIQUE;


// 2. indices
// dias por jornada
CREATE INDEX dia_academico_jornada_fecha IF NOT EXISTS FOR (n:DiaAcademico) ON (n.idJornada, n.fecha);
CREATE INDEX dia_jornada_jornada_fecha IF NOT EXISTS FOR (n:DiaJornada) ON (n.idJornada, n.fecha);
// calendario
CREATE INDEX dia_jornada_anio IF NOT EXISTS FOR (n:DiaJornada) ON (n.anio);
// fechas
CREATE INDEX asistencia_fecha IF NOT EXISTS FOR (n:Asistencia) ON (n.fecha);
CREATE INDEX incidencia_fecha IF NOT EXISTS FOR (n:Incidencia) ON (n.fecha);
CREATE INDEX suspension_inicio IF NOT EXISTS FOR (n:Suspension) ON (n.fechaInicio);
// busquedas
CREATE INDEX estudiante_codigo IF NOT EXISTS FOR (n:Estudiante) ON (n.codigoPersonal);
CREATE INDEX seccion_anio IF NOT EXISTS FOR (n:Seccion) ON (n.anio);


// 3. datos fijos
UNWIND [
  {codigo: 'PRESENTE', idEstado: 1, nombre: 'Presente', descripcion: 'Registró su asistencia dentro de la tolerancia del inicio de clases.'},
  {codigo: 'TARDE',    idEstado: 2, nombre: 'Tarde',    descripcion: 'Registró su asistencia después de la tolerancia del inicio de clases.'},
  {codigo: 'AUSENTE',  idEstado: 3, nombre: 'Ausente',  descripcion: 'No se presentó a estudiar.'},
  {codigo: 'SUSPENDIDO', idEstado: 4, nombre: 'Suspendido', descripcion: 'Día de una suspensión del estudiante: no cuenta en las métricas.'},
  {codigo: 'JUSTIFICADO', idEstado: 5, nombre: 'Justificado', descripcion: 'Día de un permiso justificado (médico, familiar u otro): no cuenta en las métricas.'}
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
