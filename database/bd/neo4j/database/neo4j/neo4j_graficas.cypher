// consultas de las gráficas
// panel diario: varias jornadas ($p.jornadas) y varios bimestres ($p.bimestres) a la vez;
// $p.secciones acota al alcance de un docente (null = todas).
// el día en curso cuenta solo lo ya registrado hasta que termina la jornada,
// para que las gráficas se muevan durante el día sin contar como ausentes
// a quienes aún no llegan.

// @consulta panel_asistencia
// asistencia por jornada, semana y sección
WITH $p AS p
WITH p,
     coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
     coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora
MATCH (b:Bimestre)<-[:EN_BIMESTRE]-(dj:DiaAcademico)<-[:TIENE_DIA]-(j:Jornada)
WHERE b.idPeriodo IN p.bimestres
  AND j.idJornada IN p.jornadas
  AND dj.fecha <= hoy
WITH p, j, dj, (dj.fecha < hoy OR ahora >= j.horaFin) AS terminado
MATCH (j)<-[:EN_JORNADA]-(s:Seccion)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
WHERE s.anio = dj.anio
  AND (p.secciones IS NULL OR s.idGradoSeccion IN p.secciones)
  AND i.fechaInicio <= dj.fecha AND i.fechaFinEfectiva >= dj.fecha
OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
// un día Suspendido o Justificado no es un día esperado
WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
WITH j, dj, s, a
WHERE terminado OR a IS NOT NULL
RETURN j.idJornada AS idJornada, j.nombre AS jornada, toString(dj.semana) AS semana,
       s.idGradoSeccion AS idGradoSeccion, s.nombre AS seccion,
       count(DISTINCT dj.fecha) AS dias,
       count(*) AS esperados,
       count(a) AS registrados,
       count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
       count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
       count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias,
       count(CASE WHEN a.estado = 'PRESENTE' AND a.justificada THEN 1 END) AS justificadas
ORDER BY semana, idJornada, seccion;

// @consulta panel_estudiantes
// estudiantes en alerta por ausencias y punteo actitudinal
// alerta: igual que patron_asistencia_alta (10 % o más de ausencias y al menos 3)
WITH $p AS p
WITH p,
     coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
     coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
     toFloat(coalesce(p.umbralPct, 10)) AS umbralPct,
     toInteger(coalesce(p.minimo, 3)) AS minimo,
     toFloat(coalesce(p.punteoBajo, 7)) AS punteoBajo
MATCH (b:Bimestre)<-[:EN_BIMESTRE]-(dj:DiaAcademico)<-[:TIENE_DIA]-(j:Jornada)
WHERE b.idPeriodo IN p.bimestres
  AND j.idJornada IN p.jornadas
  AND dj.fecha <= hoy
WITH p, umbralPct, minimo, punteoBajo, j, dj, (dj.fecha < hoy OR ahora >= j.horaFin) AS terminado
MATCH (j)<-[:EN_JORNADA]-(s:Seccion)<-[:EN_SECCION]-(i:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante)
WHERE s.anio = dj.anio
  AND (p.secciones IS NULL OR s.idGradoSeccion IN p.secciones)
  AND i.fechaInicio <= dj.fecha AND i.fechaFinEfectiva >= dj.fecha
OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
// un día Suspendido o Justificado no es un día esperado
WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
WITH p, umbralPct, minimo, punteoBajo, e, a
WHERE terminado OR a IS NOT NULL
WITH p, umbralPct, minimo, punteoBajo, e,
     count(*) AS esperados,
     count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
// punteo de cada bimestre elegido; sin registro actitudinal el punteo sigue en 10
CALL (p, e) {
  UNWIND p.bimestres AS idPeriodo
  OPTIONAL MATCH (act:Actitudinal {clave: toString(e.idEstudiante) + '|' + toString(idPeriodo)})
  RETURN avg(coalesce(act.punteoActual, 10.0)) AS punteo
}
WITH umbralPct, minimo, punteoBajo,
     count(e) AS estudiantes,
     count(CASE WHEN ausencias >= minimo AND 100.0 * ausencias / esperados >= umbralPct THEN 1 END) AS enAlerta,
     avg(punteo) AS punteoPromedio,
     count(CASE WHEN punteo < punteoBajo THEN 1 END) AS conPunteoBajo
RETURN estudiantes, enAlerta, round(punteoPromedio, 2) AS punteoPromedio, conPunteoBajo, punteoBajo;

// @consulta panel_incidencias
// incidencias aprobadas por semana y clasificación
WITH $p AS p
MATCH (b:Bimestre)<-[:EN_BIMESTRE]-(dj:DiaJornada)<-[:EN_DIA]-(inc:Incidencia {estado: 'APROBADA'})
WHERE b.idPeriodo IN p.bimestres
  AND dj.idJornada IN p.jornadas
MATCH (inc)-[:EN_INSCRIPCION]->(:Inscripcion)-[:EN_SECCION]->(s:Seccion)
WHERE p.secciones IS NULL OR s.idGradoSeccion IN p.secciones
MATCH (inc)<-[:INCLUYE]-(act:Actitudinal)
RETURN toString(dj.semana) AS semana, inc.clasificacion AS clasificacion,
       count(inc) AS cantidad,
       count(DISTINCT act.idEstudiante) AS estudiantes,
       round(sum(inc.puntos), 2) AS puntos
ORDER BY semana, clasificacion;

// tableros de analítica: los mismos filtros que asistencia_metricas

// @consulta asistencia_dia_semana
// asistencia por día de la semana
WITH $p AS p
WITH p,
     coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
     coalesce(localtime(p.ahora), localtime({timezone: 'America/Guatemala'})) AS ahora,
     toInteger(p.idPeriodo) AS idPeriodo
WITH p, hoy, ahora, idPeriodo,
     coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
     coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
MATCH (j:Jornada)<-[:EN_JORNADA]-(s:Seccion)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
  AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
  AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
  AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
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
  AND (dj.fecha < hoy OR (dj.fecha = hoy AND ahora >= j.horaFin))
MATCH (dj)-[:EN_BIMESTRE]->(b:Bimestre)
WHERE idPeriodo IS NULL OR b.idPeriodo = idPeriodo
OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
// un día Suspendido o Justificado no es un día esperado
WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
WITH dj.diaSemana AS diaSemana,
     count(*) AS esperados,
     count(CASE WHEN a.estado = 'PRESENTE' THEN 1 END) AS presentes,
     count(CASE WHEN a.estado = 'TARDE' THEN 1 END) AS tardanzas,
     count(CASE WHEN a.estado = 'AUSENTE' THEN 1 END) AS ausencias
RETURN diaSemana, esperados, presentes, tardanzas, ausencias,
       round(100.0 * presentes / esperados, 2) AS pctAsistencia,
       round(100.0 * tardanzas / esperados, 2) AS pctTardanza,
       round(100.0 * ausencias / esperados, 2) AS pctAusencia
ORDER BY diaSemana;
