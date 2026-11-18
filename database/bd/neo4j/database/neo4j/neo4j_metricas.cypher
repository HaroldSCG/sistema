// consultas de métricas

// @consulta asistencia_metricas
// resumen de asistencia por grupo y periodo
WITH $p AS p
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
// días y estudiantes esperados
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
// asistencia del día
OPTIONAL MATCH (a:Asistencia {clave: toString(e.idEstudiante) + '|' + toString(dj.fecha)})
// un día Suspendido o Justificado no es un día esperado
WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
ORDER BY periodo, grupoNombre, grupo;

// @consulta asistencia_operativo_dia
// asistencia e incidencias del día
WITH $p AS p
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
ORDER BY jornada, seccion, estudiante;

// @consulta incidencias_metricas
// resumen de incidencias por grupo y periodo
WITH $p AS p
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
  // población del grupo
  // días esperados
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
  // incidencias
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
ORDER BY periodo, grupoNombre, grupo;

// @consulta incidencias_variacion
// compara incidencias con el periodo anterior
WITH $p AS p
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
ORDER BY grupoNombre, grupo;

// @consulta punteo_actitudinal
// resumen y cambio de punteo
WITH $p AS p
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
  // días y estudiantes esperados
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
  // bimestral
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
  // anual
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
  // por fechas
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
ORDER BY grupoNombre, grupo;

// @consulta dias_sin_incidencias
// días desde la última incidencia
WITH $p AS p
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
  // días y estudiantes esperados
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
ORDER BY grupoNombre, grupo;

// @consulta distribucion_estudiantes_incidencias
// estudiantes por cantidad de incidencias
WITH $p AS p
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
  // días y estudiantes esperados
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
ORDER BY grupoNombre, grupo, cantidadIncidencias;

// @consulta relacion_por_estudiante
// asistencia, incidencias y punteo por estudiante
WITH $p AS p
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
  // días y estudiantes esperados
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
  // un día Suspendido o Justificado no es un día esperado
  WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
// incidencias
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
// punteo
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
ORDER BY grupoNombre, estudiante;

// @consulta relacion_resumen
// relación entre asistencia e incidencias
WITH $p AS p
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
  // días y estudiantes esperados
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
  // un día Suspendido o Justificado no es un día esperado
  WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
// incidencias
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
// punteo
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
       round(asistenciaSinIncidencias, 2) AS pctAsistenciaSinIncidencias;

// @consulta relacion_por_rango_asistencia
// incidencias y punteo por rango de asistencia
WITH $p AS p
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
  // días y estudiantes esperados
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
  // un día Suspendido o Justificado no es un día esperado
  WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
// incidencias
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
// punteo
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
ORDER BY rangoAsistencia;

// @consulta patron_asistencia_alta
// estudiantes con muchas ausencias o tardanzas
WITH $p AS p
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
  // días y estudiantes esperados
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
  // un día Suspendido o Justificado no es un día esperado
  WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
ORDER BY porcentaje DESC, cantidad DESC, estudiante;

// @consulta patron_reincidencia
// estudiantes con incidencias repetidas
WITH $p AS p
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
ORDER BY incidenciasNegativas DESC, puntosRestados DESC, estudiante;

// @consulta patron_concentracion_incidencias
// grupos con muchas incidencias
WITH $p AS p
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
  // días y estudiantes esperados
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
ORDER BY incidenciasPor100 DESC, grupoNombre;

// @consulta patron_cambio_punteo
// estudiantes con cambios de punteo
WITH $p AS p
WITH p, toFloat(coalesce(p.umbral, 2)) AS umbral,
     coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy
MATCH (b1:Bimestre)-[:SIGUIENTE]->(b2:Bimestre)
WHERE (p.anio IS NULL OR b2.anio = toInteger(p.anio))
  AND (p.idPeriodo IS NULL OR b2.idPeriodo = toInteger(p.idPeriodo))
// inscritos en el periodo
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
// periodo anterior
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
ORDER BY abs(cambio) DESC, bimestre, estudiante;

// @consulta patron_incidencias_vs_asistencia
// asistencia según cantidad de incidencias
WITH $p AS p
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
  // días y estudiantes esperados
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
  // un día Suspendido o Justificado no es un día esperado
  WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
// incidencias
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
// punteo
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
ORDER BY perfil;

// @consulta patron_secciones_similares
// secciones con datos parecidos
WITH $p AS p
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
  // días y estudiantes esperados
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
  // un día Suspendido o Justificado no es un día esperado
  WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
LIMIT toInteger(coalesce($p.limite, 50));

// @consulta patron_estudiantes_similares
// estudiantes con datos parecidos
WITH $p AS p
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
  // días y estudiantes esperados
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
  // un día Suspendido o Justificado no es un día esperado
  WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
// incidencias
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
// punteo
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
LIMIT toInteger(coalesce($p.limite, 10));

// @consulta calidad_cobertura
// días con registros faltantes
WITH $p AS p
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
// días y estudiantes esperados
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
// un día Suspendido o Justificado no es un día esperado
WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
WITH j, s, dj, count(*) AS esperados, count(a) AS realizados
WHERE realizados < esperados
RETURN toString(dj.fecha) AS fecha, j.nombre AS jornada, s.nombre AS seccion,
       esperados AS registrosEsperados, realizados AS registrosRealizados,
       esperados - realizados AS faltantes,
       round(100.0 * realizados / esperados, 2) AS pctCobertura,
       dj.cerrado AS cierreEjecutado
ORDER BY fecha, jornada, seccion;

// @consulta calidad_sin_capturas
// posibles fallas de captura
WITH $p AS p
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
// días y estudiantes esperados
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
// un día Suspendido o Justificado no es un día esperado
WITH * WHERE a IS NULL OR NOT a.estado IN ['SUSPENDIDO', 'JUSTIFICADO']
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
ORDER BY fecha, jornada, seccion;

// @consulta calidad_dias_sin_cierre
// días sin cierre
WITH $p AS p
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
ORDER BY fecha, jornada;


// @consulta suspensiones_metricas
// suspensiones por grupo y periodo (por la fecha de inicio)
WITH $p AS p
WITH p,
     coalesce(date(p.hoy), date({timezone: 'America/Guatemala'})) AS hoy,
     coalesce(p.nivel, 'INSTITUCION') AS nivel,
     coalesce(p.agrupacion, 'TOTAL') AS agrupacion,
     toInteger(p.idPeriodo) AS idPeriodo,
     coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
     coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
MATCH (e:Estudiante)-[:TIENE_SUSPENSION]->(su:Suspension {estado: 'VIGENTE'})-[:DEL_BIMESTRE]->(b:Bimestre)
// solo las disciplinarias: los permisos justificados se analizan en Suspensiones y permisos
WHERE coalesce(su.tipo, 'DISCIPLINARIA') = 'DISCIPLINARIA'
  AND (idPeriodo IS NULL OR b.idPeriodo = idPeriodo)
  AND (desde IS NULL OR su.fechaFin >= desde)
  AND (hasta IS NULL OR su.fechaInicio <= hasta)
  AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
MATCH (su)-[:EN_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
      (s)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
  AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
  AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
  AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
WITH hoy, e, su,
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
       WHEN 'DIA'      THEN toString(su.fechaInicio)
       WHEN 'SEMANA'   THEN toString(date.truncate('week', su.fechaInicio))
       WHEN 'MES'      THEN substring(toString(su.fechaInicio), 0, 7)
       WHEN 'BIMESTRE' THEN b.clave
       WHEN 'ANIO'     THEN toString(b.anio)
       ELSE 'TOTAL' END AS periodo
RETURN grupo, grupoNombre, periodo,
       count(su) AS suspensiones,
       count(DISTINCT e) AS estudiantes,
       sum(su.diasLectivos) AS diasSuspendidos,
       round(1.0 * sum(su.diasLectivos) / count(su), 2) AS promedioDias,
       count(CASE WHEN su.fechaInicio <= hoy AND su.fechaFin >= hoy THEN 1 END) AS enCurso,
       count(CASE WHEN su.fechaInicio > hoy THEN 1 END) AS programadas,
       count(CASE WHEN su.levantada THEN 1 END) AS levantadas,
       count(CASE WHEN su.idSolicitud IS NOT NULL THEN 1 END) AS porIncidencia
ORDER BY periodo, suspensiones DESC, grupoNombre;

// @consulta suspensiones_estudiantes
// estudiantes suspendidos en el periodo, los de más días primero
WITH $p AS p
WITH p,
     toInteger(p.idPeriodo) AS idPeriodo,
     coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
     coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
MATCH (e:Estudiante)-[:TIENE_SUSPENSION]->(su:Suspension {estado: 'VIGENTE'})-[:DEL_BIMESTRE]->(b:Bimestre)
// solo las disciplinarias: los permisos justificados se analizan en Suspensiones y permisos
WHERE coalesce(su.tipo, 'DISCIPLINARIA') = 'DISCIPLINARIA'
  AND (idPeriodo IS NULL OR b.idPeriodo = idPeriodo)
  AND (desde IS NULL OR su.fechaFin >= desde)
  AND (hasta IS NULL OR su.fechaInicio <= hasta)
  AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
MATCH (su)-[:EN_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
      (s)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
  AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
  AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
  AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
WITH e, s, su ORDER BY su.fechaInicio
WITH e, collect(DISTINCT s.nombre) AS secciones,
     count(su) AS suspensiones,
     sum(su.diasLectivos) AS diasSuspendidos,
     max(su.fechaInicio) AS ultimaSuspension
RETURN e.nombreCompleto + ' (' + e.codigoPersonal + ')' AS estudiante,
       secciones, suspensiones, diasSuspendidos, ultimaSuspension
ORDER BY diasSuspendidos DESC, suspensiones DESC, estudiante;

// @consulta suspensiones_por_categoria
// suspensiones según la categoría de la incidencia que las originó
WITH $p AS p
WITH p,
     toInteger(p.idPeriodo) AS idPeriodo,
     coalesce(date(p.desde), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 1, day: 1}) END) AS desde,
     coalesce(date(p.hasta), CASE WHEN p.anio IS NULL THEN null
                                  ELSE date({year: toInteger(p.anio), month: 12, day: 31}) END) AS hasta
MATCH (e:Estudiante)-[:TIENE_SUSPENSION]->(su:Suspension {estado: 'VIGENTE'})-[:DEL_BIMESTRE]->(b:Bimestre)
// solo las disciplinarias: los permisos justificados se analizan en Suspensiones y permisos
WHERE coalesce(su.tipo, 'DISCIPLINARIA') = 'DISCIPLINARIA'
  AND (idPeriodo IS NULL OR b.idPeriodo = idPeriodo)
  AND (desde IS NULL OR su.fechaFin >= desde)
  AND (hasta IS NULL OR su.fechaInicio <= hasta)
  AND (p.idEstudiante IS NULL OR e.idEstudiante = toInteger(p.idEstudiante))
MATCH (su)-[:EN_INSCRIPCION]->(i:Inscripcion)-[:EN_SECCION]->(s:Seccion)-[:EN_JORNADA]->(j:Jornada),
      (s)-[:DE_GRADO]->(g:Grado)-[:DEL_NIVEL]->(n:NivelAcademico)
WHERE (p.idJornada IS NULL OR j.idJornada = toInteger(p.idJornada))
  AND (p.codigoNivel IS NULL OR n.codigo = p.codigoNivel)
  AND (p.claveGrado IS NULL OR g.clave = p.claveGrado)
  AND (p.idGradoSeccion IS NULL OR s.idGradoSeccion = toInteger(p.idGradoSeccion))
OPTIONAL MATCH (s)-[:DE_CARRERA]->(c:Carrera)
WITH * WHERE p.idCarrera IS NULL OR c.idCarrera = toInteger(p.idCarrera)
OPTIONAL MATCH (su)-[:POR_INCIDENCIA]->(:Incidencia)-[:DE_CATEGORIA]->(cat:Categoria)
RETURN coalesce(cat.nombre, 'Sin incidencia registrada') AS categoria,
       cat.clasificacion AS clasificacion,
       count(su) AS suspensiones,
       count(DISTINCT e) AS estudiantes,
       sum(su.diasLectivos) AS diasSuspendidos
ORDER BY suspensiones DESC, categoria;
