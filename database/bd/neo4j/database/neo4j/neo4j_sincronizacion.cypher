// sincronización de datos


// @sentencia marca_leer
OPTIONAL MATCH (s:Sincronizacion {paso: $paso})
RETURN s.marcaAgua AS marcaAgua;


// @sentencia marca_guardar
MERGE (s:Sincronizacion {paso: $paso})
SET s.marcaAgua = $marcaAgua,
    s.ultimaEjecucion = datetime(),
    s.filasUltimaEjecucion = $cantidad
RETURN s.paso AS paso;


// @sentencia anios_calendario
// años con calendario
MATCH (d:DiaJornada)
RETURN collect(DISTINCT d.anio) AS anios;


// @sentencia anios
UNWIND $filas AS r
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
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia bimestres
UNWIND $filas AS r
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
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia jornadas
UNWIND $filas AS r
MERGE (j:Jornada {idJornada: toInteger(r.idJornada)})
SET j.nombre = r.nombre,
    j.horaInicio = localtime(r.horaInicio),
    j.horaFin = localtime(r.horaFin),
    j.toleranciaMin = toInteger(r.toleranciaMin),
    j.anticipacionMin = toInteger(r.anticipacionMin),
    j.diasHabiles = [x IN split(coalesce(r.diasHabiles, ''), ',') WHERE x <> '' | toInteger(x)]
WITH count(j) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia niveles
UNWIND $filas AS r
MERGE (n:NivelAcademico {idNivel: toInteger(r.idNivel)})
SET n.codigo = r.codigo,
    n.nombre = r.nombre
WITH count(n) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia carreras
UNWIND $filas AS r
MERGE (c:Carrera {idCarrera: toInteger(r.idCarrera)})
SET c.nombre = r.nombre,
    c.estado = CASE toInteger(r.estado) WHEN 1 THEN 'ACTIVA' ELSE 'INACTIVA' END
WITH count(c) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia categorias
UNWIND $filas AS r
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
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia calendario
// actualiza el calendario completo
UNWIND $filas AS r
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
  WITH [r IN $filas | r.clave] AS claves
  MATCH (d:DiaJornada)
  WHERE d.anio IN $anios AND NOT d.clave IN claves
  WITH d, COUNT { (d)<-[:EN_DIA]-() } AS eventos
  FOREACH (_ IN CASE WHEN eventos = 0 THEN [1] ELSE [] END | DETACH DELETE d)
  FOREACH (_ IN CASE WHEN eventos > 0 THEN [1] ELSE [] END |
           SET d.tipo = 'FUERA_DE_CALENDARIO', d.lectivo = false
           REMOVE d:DiaAcademico)
}
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia secciones
UNWIND $filas AS r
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
// actualiza la estructura de la sección
CALL (s) {
  OPTIONAL MATCH (s)-[x:DE_GRADO|EN_JORNADA|DE_CARRERA|DEL_ANIO]->()
  DELETE x
}
MERGE (s)-[:DE_GRADO]->(g)
MERGE (s)-[:EN_JORNADA]->(j)
MERGE (s)-[:DEL_ANIO]->(a)
FOREACH (_ IN CASE WHEN c IS NULL THEN [] ELSE [1] END | MERGE (s)-[:DE_CARRERA]->(c))
WITH count(s) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia estudiantes
UNWIND $filas AS r
MERGE (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
SET e.codigoPersonal = r.codigoPersonal,
    e.nombre = r.nombre,
    e.apellido = r.apellido,
    e.nombreCompleto = r.nombre + ' ' + r.apellido,
    e.estado = CASE toInteger(r.estado) WHEN 1 THEN 'ACTIVO' ELSE 'INACTIVO' END
WITH count(e) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia inscripciones
UNWIND $filas AS r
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
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia asistencias
UNWIND $filas AS r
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
// actualiza el estado
CALL (a, es) {
  OPTIONAL MATCH (a)-[x:CON_ESTADO]->(otro:EstadoAsistencia)
  WHERE otro <> es
  DELETE x
}
MERGE (a)-[:CON_ESTADO]->(es)
WITH count(a) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia justificaciones
UNWIND $filas AS r
MATCH (a:Asistencia {idAsistencia: toInteger(r.idAsistencia)})
SET a.justificada = (toInteger(r.justificada) = 1)
WITH count(a) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia actitudinal
UNWIND $filas AS r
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
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia incidencias
// incluye todas; el punteo se actualiza después
UNWIND $filas AS r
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
RETURN size($filas) AS recibidas, aplicadas;


// @sentencia suspensiones
// incluye las anuladas; las métricas filtran por estado
UNWIND $filas AS r
MATCH (e:Estudiante {idEstudiante: toInteger(r.idEstudiante)})
MATCH (i:Inscripcion {idHistorial: toInteger(r.idHistorial)})
MATCH (b:Bimestre {idPeriodo: toInteger(r.idPeriodo)})
MERGE (s:Suspension {idSuspension: toInteger(r.idSuspension)})
SET s.idEstudiante = e.idEstudiante,
    s.idPeriodo = b.idPeriodo,
    s.idSolicitud = toInteger(r.idSolicitud),
    s.tipo = coalesce(r.tipo, 'DISCIPLINARIA'),
    s.motivo = r.motivo,
    s.fechaInicio = date(r.fechaInicio),
    s.fechaFin = date(r.fechaFin),
    s.fechaFinOriginal = date(r.fechaFinOriginal),
    s.diasLectivos = toInteger(r.diasLectivos),
    s.estado = r.estado,
    s.levantada = (toInteger(r.levantada) = 1),
    s.fechaRegistro = localdatetime(r.fechaRegistro)
MERGE (e)-[:TIENE_SUSPENSION]->(s)
MERGE (s)-[:EN_INSCRIPCION]->(i)
MERGE (s)-[:DEL_BIMESTRE]->(b)
WITH s, r
// la incidencia que la originó, si ya está en Neo4j
CALL (s, r) {
  OPTIONAL MATCH (inc:Incidencia {idSolicitud: toInteger(r.idSolicitud)})
  FOREACH (_ IN CASE WHEN inc IS NULL THEN [] ELSE [1] END | MERGE (s)-[:POR_INCIDENCIA]->(inc))
}
WITH count(s) AS aplicadas
RETURN size($filas) AS recibidas, aplicadas;

// limpieza completa

// @sentencia reconciliar_estudiantes
MATCH (e:Estudiante)
WHERE NOT e.idEstudiante IN $ids
WITH e, EXISTS { (e)-[:TIENE_INSCRIPCION|TIENE_ASISTENCIA|TIENE_ACTITUDINAL]->() } AS conHistoria
FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE e)
RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
       count(CASE WHEN conHistoria THEN 1 END) AS conservados;


// @sentencia reconciliar_secciones
MATCH (s:Seccion)
WHERE NOT s.idGradoSeccion IN $ids
WITH s, EXISTS { (s)<-[:EN_SECCION]-() } AS conHistoria
FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE s)
RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
       count(CASE WHEN conHistoria THEN 1 END) AS conservados;


// @sentencia reconciliar_carreras
MATCH (c:Carrera)
WHERE NOT c.idCarrera IN $ids
WITH c, EXISTS { (c)<-[:DE_CARRERA]-() } AS conHistoria
FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE c)
RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
       count(CASE WHEN conHistoria THEN 1 END) AS conservados;


// @sentencia reconciliar_niveles
MATCH (n:NivelAcademico)
WHERE NOT n.idNivel IN $ids
WITH n, EXISTS { (n)<-[:DEL_NIVEL]-(:Grado)<-[:DE_GRADO]-() } AS conHistoria
FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE n)
RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
       count(CASE WHEN conHistoria THEN 1 END) AS conservados;


// @sentencia reconciliar_categorias
MATCH (c:Categoria)
WHERE NOT c.idCategoria IN $ids
WITH c, EXISTS { (c)<-[:DE_CATEGORIA]-() } AS conHistoria
FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE c)
RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
       count(CASE WHEN conHistoria THEN 1 END) AS conservados;


// @sentencia reconciliar_jornadas
MATCH (j:Jornada)
WHERE NOT j.idJornada IN $ids
WITH j, EXISTS { (j)<-[:EN_JORNADA]-() } OR EXISTS { (j)-[:TIENE_DIA]->()<-[:EN_DIA]-() } AS conHistoria
CALL (j, conHistoria) {
  WITH j WHERE NOT conHistoria
  OPTIONAL MATCH (j)-[:TIENE_DIA]->(d:DiaJornada)
  DETACH DELETE d
}
FOREACH (_ IN CASE WHEN conHistoria THEN [] ELSE [1] END | DETACH DELETE j)
RETURN count(CASE WHEN NOT conHistoria THEN 1 END) AS eliminados,
       count(CASE WHEN conHistoria THEN 1 END) AS conservados;


// @sentencia limpiar_grados
MATCH (g:Grado)
WHERE NOT EXISTS { (g)<-[:DE_GRADO]-(:Seccion) }
DETACH DELETE g
RETURN count(*) AS eliminados;


// @sentencia resumen
RETURN COUNT { (:Anio) } AS anios,
       COUNT { (:Bimestre) } AS bimestres,
       COUNT { (:Jornada) } AS jornadas,
       COUNT { (:DiaJornada) } AS diasCalendario,
       COUNT { (:DiaAcademico) } AS diasAcademicos,
       COUNT { (:Seccion) } AS secciones,
       COUNT { (:Estudiante) } AS estudiantes,
       COUNT { (:Inscripcion) } AS inscripciones,
       COUNT { (:Asistencia) } AS asistencias,
       COUNT { (:Actitudinal) } AS punteos,
       COUNT { (:Incidencia) } AS incidencias,
       COUNT { (:Suspension) } AS suspensiones;
