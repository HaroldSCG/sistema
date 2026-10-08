# Asistencia QR — Plan de módulos y páginas

Oct 6, 2026 · @harold

## Resumen

El sistema completo se organiza en 12 módulos y unas 40 páginas, todas construidas en Laravel + Filament encima de lo que la base ya resuelve: la lógica de negocio vive en los procedimientos `sp_*`, las reglas en los triggers y los reportes en las vistas `v_*` y en Neo4j. La aplicación no reimplementa reglas; solo pide datos, llama procedimientos y muestra resultados o errores.

La página de registro por QR queda fuera de esta fase, pero el plan le deja el espacio listo: usa el mismo `sp_registrar_asistencia` con método `QR`.

### Principios de implementación

1. **Tres tipos de tabla, tres formas de escribir.**
   - Catálogos editables (Estudiante, Docente\_guia, Jornada, Jornada\_dia, Dia\_no\_laborable\_jornada, Nivel\_academico, Carrera, Grado\_seccion, Categoria\_incidencia\_actitudinal): Resource de Filament con Eloquent normal. Los triggers de validación normalizan y devuelven mensajes claros.
   - Tablas protegidas (Asignacion\_docente, Historial\_estudiante, Asistencia, Justificacion\_inasistencia, Solicitud\_actitudinal, Bitacora\_actitudinal, Actitudinal\_est, Periodo\_jornada, Cierre\_asistencia, Ciclo\_escolar): solo lectura en Eloquent; toda escritura pasa por una acción que llama al `sp_*` correspondiente.
   - Vistas `v_*`: modelos de solo lectura para tablas, filtros y reportes.
2. **Una capa de servicio para los procedimientos.** Una clase (p. ej. `ProcedimientosBD`) con un método por `sp_*`, que hace `CALL`, lee el `SELECT` final y convierte `SQLSTATE 45000` en una excepción de negocio con el `MESSAGE_TEXT` original. Filament muestra ese texto tal cual en una notificación: los mensajes ya están escritos para el usuario.
3. **Nunca dentro de `DB::transaction()`.** Los procedimientos rechazan una transacción abierta (`prv_validar_sin_transaccion`). La capa de servicio llama cada `sp_*` suelto y deja que él maneje su transacción.
4. **Usuario responsable siempre del lado del servidor.** Los parámetros `p_usuario` se llenan con el correo del usuario autenticado, nunca desde el formulario.
5. **Hora del colegio.** La app usa `America/Guatemala`, igual que `fn_ahora()`. Los formularios no envían fecha/hora cuando el SP acepta `NULL` = ahora.
6. **MySQL para operar, Neo4j para analizar.** Las páginas operativas y los reportes oficiales leen MySQL; los tableros analíticos y de patrones leen las consultas de `neo4j_metricas.cypher`, alimentadas por el sincronizador.
7. **Permisos reales en la BD.** El usuario `app_asistencia` solo tiene `INSERT/UPDATE/DELETE` en catálogos y `EXECUTE` en procedimientos; la app nunca debe necesitar más.

## Roles y permisos

Se proponen cinco roles. La base no tiene tabla de usuarios ni roles, así que viven en Laravel (`users` + un paquete de roles como Filament Shield o spatie/permission).

| Rol | Qué hace | Alcance |
| --- | --- | --- |
| Administrador | Configura año, bimestres, jornadas, catálogos, usuarios; corre mantenimiento y auditoría | Todo |
| Dirección / Coordinación | Aprueba justificaciones e incidencias, corrige asistencias, ve todos los reportes | Todo, sin configuración técnica |
| Secretaría | Inscribe, traslada y retira estudiantes; registra justificaciones a nombre de familias; registra asistencia manual | Operación diaria |
| Docente guía | Ve sus secciones, pasa lista manual, solicita incidencias actitudinales y justificaciones | Solo secciones donde tiene asignación vigente |
| Lector QR (cuenta técnica) | Solo llama `sp_registrar_asistencia` con método QR | Página de escaneo, fase futura |

Para restringir al docente a sus secciones hace falta ligar `users` con `Docente_guia` (ver Decisiones pendientes). El alcance se calcula con `v_asignacion_docente` donde `ID_estado_actual = 1`.

## Mapa de navegación

&#91;embedded content: menú del sistema · 12 módulos, 41 páginas\]

El menú lateral se ordena por frecuencia de uso: lo diario arriba a la izquierda, la configuración del año en medio, reportes y sistema a la derecha. La ficha del estudiante es la página a la que llegan casi todos los enlaces.

## Módulos y páginas

Cada página indica qué muestra, qué acciones ofrece y qué objeto de la base usa. Lo marcado *(futuro)* queda para la fase QR.

### 1. Panel de inicio

**Panel diario** — la primera pantalla de todos los roles.

- Una tarjeta por jornada con: estado del día (no lectivo y su motivo, en registro, terminada, cerrada), inscritos vigentes, presentes, tardes, ausentes y sin registro.
- Lista de secciones sin ninguna captura en una jornada que sí tiene capturas (posible falla de lector o docente que no pasó lista).
- Contadores con enlace: justificaciones pendientes, solicitudes actitudinales pendientes, días lectivos pasados sin cierre.
- El docente ve solo sus secciones.
- BD: `Asistencia` (índice fecha + estado), `v_historial_estudiante`, `Cierre_asistencia`, `fn_motivo_dia_no_lectivo`; o la consulta Neo4j `asistencia_operativo_dia`.

### 2. Calendario académico

**Años académicos** — lista de `Ciclo_escolar` con, por jornada, cuántos bimestres tienen fechas (0/4 a 4/4).

- Acción *Crear año* → `sp_crear_anio_academico`. No hay editar ni eliminar (el trigger lo prohíbe).
- Acción *Reparar filas de jornadas* → `sp_generar_periodos_jornada` (solo administrador).

**Bimestres por jornada** — selector de año; matriz jornada × B1–B4 con inicio y fin.

- Formulario por jornada con las 8 fechas; el inicio de cada bimestre se autocompleta con el día siguiente al fin del anterior.
- Guardar → `sp_configurar_bimestres_jornada`. Si rechaza por asistencias, cierres o incidencias existentes, se muestra el mensaje del SP.

**Feriados y suspensiones** — calendario mensual coloreado por jornada + tabla de `Dia_no_laborable_jornada`.

- Registrar → `sp_registrar_dia_no_laborable` (una jornada o todas).
- Anular → `UPDATE Estado = 2` directo (permitido). Si la fecha ya pasó, ofrecer en seguida *Cerrar ese día* → `sp_cerrar_asistencia_dia`, porque nadie generó sus ausencias.
- Al registrar un feriado en una fecha con asistencias, advertir: quedan fuera de métricas y la auditoría (control 21) las marcará.

**Jornadas** — Resource directo de `Jornada` + `Jornada_dia`.

- Nombre, hora inicio y fin, tolerancia, anticipación; casillas lunes a domingo (activo/inactivo).
- Vista previa calculada: escaneo abre a las X, Presente hasta Y, Tarde hasta Z, cierre a Z.
- Aviso al cambiar horario: no recalcula asistencias pasadas; la auditoría (control 24) las listará.

### 3. Estructura académica

**Niveles** — los 4 fijos (PRE, PRI, BAS, DIV). Solo se edita el nombre; el código queda bloqueado si hay secciones.

**Carreras** — Resource directo; activar/inactivar en lugar de eliminar (la FK impide borrar una carrera usada).

**Secciones** — tabla de `Grado_seccion` filtrable por año, nivel, jornada y carrera.

- Columnas: texto legible (`fn_texto_grado_seccion`), jornada, docente vigente, inscritos vigentes.
- Formulario: año, nivel, grado (opciones según nivel; DIV muestra 4to–6to), letra, jornada, carrera (visible solo en DIV).
- En una sección con estudiantes o docentes, los campos estructurales se muestran bloqueados (el trigger igual lo impide).
- Acción de conveniencia *Copiar secciones al año siguiente*: inserta las mismas combinaciones en el año nuevo.

**Detalle de sección** — pestañas: Estudiantes (vigentes y anteriores), Docentes (historial), Asistencia (`v_metricas_asistencia_seccion` por bimestre), Actitudinal (punteos del grupo).

### 4. Estudiantes

**Listado** — código, nombre, estado, sección y jornada vigentes (`v_historial_estudiante` con `Vigente = 1`). Filtros por año, sección, estado, sin inscripción.

- Crear y editar ficha directo en `Estudiante`.
- *Desactivar* solo aparece si no hay inscripción abierta; si la hay, el botón lleva a *Retirar*.

**Ficha del estudiante** — la página central del sistema.

- Encabezado: datos, estado, sección vigente, punteo del bimestre actual, % de asistencia del año.
- Pestaña Inscripciones: línea de tiempo con tipo de ingreso y salida, motivos y usuarios.
- Pestaña Asistencia: calendario mensual por color (Presente, Tarde, Ausente, justificada, no lectivo) + `v_metricas_asistencia_estudiante` por bimestre.
- Pestaña Justificaciones: solicitadas, estado y resolución.
- Pestaña Actitudinal: punteo por bimestre (`v_resumen_actitudinal`), bitácora de movimientos y solicitudes.
- Pestaña QR *(futuro)*: código imprimible del estudiante.
- Acciones: *Inscribir* → `sp_inscribir_estudiante`; *Trasladar* → `sp_trasladar_estudiante`; *Retirar* (con opción de desactivar) → `sp_retirar_estudiante`.

**Inscripción masiva** — elegir sección y fecha, marcar varios estudiantes; la app llama `sp_inscribir_estudiante` uno por uno y muestra qué se inscribió y qué falló con su mensaje.

### 5. Docentes guía

**Listado** — Resource directo de `Docente_guia`: código, nombre, teléfono, correo, estado, secciones vigentes.

- *Desactivar* abre una confirmación que explica el efecto del trigger: sus asignaciones vigentes terminan ayer y las programadas se cancelan. Muestra cuáles antes de confirmar.

**Ficha del docente** — datos + historial de asignaciones desde `v_asignacion_docente` (sección, fechas, estado actual, motivo).

### 6. Asignación docente

**Tablero de asignaciones** — selector de año; una fila por sección con docente vigente, docente programado (si hay) y estado. Secciones sin docente hoy, resaltadas.

- *Asignar* (sección sin docente en el rango) → `sp_asignar_docente`.
- *Cambiar docente* desde una fecha, con motivo → `sp_cambiar_docente`.
- *Quitar docente* con fecha fin y motivo → `sp_quitar_docente`.
- *Cancelar programada* → `sp_cancelar_asignacion_docente`.
- Cada fila se expande en una línea de tiempo de la sección: quién estuvo, desde y hasta cuándo, y por qué cambió.

### 7. Asistencia

**Pasar lista manual** — elegir sección y fecha (hoy por defecto).

- Lista de inscritos vigentes en esa fecha, con su registro actual o *Sin registro*.
- Por estudiante: *Marcar llegada* con hora (por defecto ahora) → `sp_registrar_asistencia` con método `Manual`. El SP decide Presente o Tarde; la página muestra la ventana de la jornada para que no haya sorpresas.
- Si ya tiene registro, el botón cambia a *Corregir*.
- El día no lectivo se muestra bloqueado con su motivo (`fn_motivo_dia_no_lectivo`).

**Registro de asistencia** — consulta general de `v_asistencia_detalle`.

- Filtros: rango de fechas, jornada, nivel, grado, sección, estudiante, estado, método, corregida, justificada, cuenta en métricas.
- Columnas: fecha, hora, estudiante, sección, estado, método, bimestre, justificada, corregida.
- Exportar a Excel.

**Corregir asistencia** — modal desde cualquier fila.

- Hora nueva (o vacía = Ausente), observación y motivo obligatorio → `sp_corregir_asistencia`.
- Muestra la corrección anterior: quién, cuándo, por qué. Si hay justificación pendiente y la hora daría Presente, el SP lo rechaza y se muestra su mensaje.

**Cierres de asistencia** — estado del cierre automático.

- Tabla de `Cierre_asistencia`: jornada, fecha, ausencias generadas, usuario y hora.
- Lista de días lectivos pasados sin cierre (control 25 de la auditoría) con acción *Cerrar día* → `sp_cerrar_asistencia_dia`.
- Acción *Ejecutar cierre pendiente ahora* → `sp_cerrar_asistencia_pendiente` (útil si el evento estuvo detenido).

**Escaneo QR** *(futuro)* — pantalla de kiosco: cámara o lector, nombre y foto del estudiante, estado resultante en grande, sonido de éxito o error. Llama `sp_registrar_asistencia` con método `QR`.

### 8. Justificaciones

**Solicitar justificación** — desde el registro de asistencia o la ficha del estudiante; solo en asistencias Ausente o Tarde sin justificación activa.

- Tipo, descripción, documento de respaldo (archivo en storage de Laravel; se guarda su URL) → `sp_solicitar_justificacion`.

**Bandeja de pendientes** — ordenada por fecha de registro (índice `Estado_justificacion, Fecha_registro`).

- Columnas: estudiante, sección, fecha y estado de la asistencia, tipo, descripción, documento, días de espera.
- *Aprobar* o *Rechazar* (comentario obligatorio al rechazar) → `sp_resolver_justificacion`.

**Historial** — todas las justificaciones con filtros por estado, fecha, sección y quien resolvió.

### 9. Control actitudinal

**Categorías** — Resource directo de `Categoria_incidencia_actitudinal`: nombre, severidad, suma/resta (derivado, se muestra como etiqueta), puntos mínimo y máximo, estado.

- La severidad aparece bloqueada si la categoría ya tiene solicitudes.

**Nueva incidencia** — estudiante, categoría, fecha, descripción y puntos.

- Al elegir categoría se muestra su rango; si mínimo = máximo, los puntos se llenan solos y se bloquean.
- Se muestra el punteo actual del estudiante en ese bimestre y una advertencia si al aprobar quedaría fuera de 0–10.
- Guardar → `sp_solicitar_incidencia_actitudinal` (queda Pendiente; no cambia puntos).

**Bandeja de solicitudes** — pendientes ordenadas por fecha (índice `Estado_solicitud, Fecha_solicitud`).

- Columnas: estudiante, sección, fecha, categoría, severidad, puntos, punteo actual, quien solicita.
- *Aprobar* (comentario opcional) o *Rechazar* (comentario obligatorio) → `sp_resolver_incidencia_actitudinal`. Si la suma pasa de 10 o la resta baja de 0, se muestra el mensaje del SP.

**Punteos por sección** — selector de año, bimestre y sección; tabla de `v_resumen_actitudinal`: punteo final, sumado, restado, conteo por severidad.

- Clic en un estudiante abre su bitácora (`Bitacora_actitudinal`): anterior → nuevo, puntos, comentario, responsable, fecha.
- Pestaña anual: `v_resumen_actitudinal_anual`.
- Acción de administrador *Inicializar bimestre* → `sp_inicializar_actitudinal_periodo` (el mantenimiento horario ya lo hace).

### 10. Reportes oficiales (MySQL)

Reportes imprimibles y exportables (Excel y PDF) con la cifra oficial, calculada solo sobre días cerrados y sin feriado.

- **Asistencia por estudiante, sección, grado y jornada** — `v_metricas_asistencia_estudiante`, `_seccion`, `_grado`, `_jornada`; filtros año y bimestre.
- **Resumen actitudinal** — bimestral y anual por sección.
- **Boletín del estudiante** — una página por estudiante: asistencia y punteo por bimestre, justificaciones e incidencias graves. Impresión por sección completa.
- **Listado de inscritos** — por sección y fecha de corte, con altas, traslados y retiros del periodo.

### 11. Analítica (Neo4j)

Tableros de exploración que leen las consultas de `neo4j_metricas.cypher`. Todos comparten una barra de filtros: año, bimestre o rango de fechas; jornada, nivel, grado, sección, carrera, estudiante; nivel de agrupación (institución → estudiante) y periodo (día, semana, mes, bimestre, año); incluir día en curso.

- **Asistencia** — `asistencia_metricas`: líneas de tendencia y tabla por grupo (asistencia, tardanza, ausencia, puntualidad, cobertura).
- **Incidencias** — `incidencias_metricas`, `incidencias_variacion`, `distribucion_estudiantes_incidencias`, `dias_sin_incidencias`: tasa de afectados, reincidencia, variación contra el periodo anterior, racha sin incidencias.
- **Punteo actitudinal** — `punteo_actitudinal`, `patron_cambio_punteo`: promedio por grupo, variación y estudiantes con cambios fuertes.
- **Alertas** — `patron_asistencia_alta`, `patron_reincidencia`, `patron_concentracion_incidencias`: listas accionables con enlace a la ficha.
- **Relación asistencia–conducta** — `relacion_resumen`, `relacion_por_rango_asistencia`, `patron_incidencias_vs_asistencia`, `relacion_por_estudiante`: correlaciones y comparación por perfil.
- **Similitud** — `patron_estudiantes_similares`, `patron_secciones_similares`: elegir un estudiante o ver pares de secciones parecidas.
- **Calidad de datos** — `calidad_cobertura`, `calidad_sin_capturas`, `calidad_dias_sin_cierre`: días y secciones con registros faltantes.

### 12. Administración

- **Usuarios y roles** — alta de usuarios, rol, y vínculo con su `Docente_guia` cuando aplique.
- **Mantenimiento** — estado del `event_scheduler`, último cierre y último mantenimiento; botón *Ejecutar mantenimiento* → `sp_mantenimiento`, con el resumen que devuelve (historiales y asignaciones cerrados, sincronizadas, punteos creados).
- **Auditoría de consistencia** — `sp_auditoria_consistencia`: los 31 controles en OK o REVISAR; cada control en REVISAR enlaza a la página donde se corrige.
- **Sincronización Neo4j** — nodos `Sincronizacion`: paso, marca de agua, última ejecución, filas; botones *Sincronizar ahora* (incremental) y *Reconstruir* (completa), y el conteo de nodos de la consulta `resumen`.

## Fases de implementación

El orden lo dicta la base: no se puede inscribir sin sección, ni registrar asistencia sin bimestres configurados. Cada fase termina con algo usable y una condición para pasar a la siguiente.

1. **Cimientos** — proyecto Laravel + Filament, conexión con el usuario `app_asistencia`, zona horaria, autenticación, roles, la capa de servicio de procedimientos con su manejo de errores y una página de prueba que llame `sp_auditoria_consistencia`.
   - Listo cuando: un error de un SP llega a la pantalla con su mensaje original.
2. **Configuración del año** — módulos 2 y 3: años, bimestres, feriados, jornadas, niveles, carreras, secciones.
   - Listo cuando: existe un año con los 4 bimestres de cada jornada y sus secciones.
3. **Personas y matrícula** — módulos 4, 5 y 6: estudiantes, ficha (sin pestañas de asistencia aún), docentes, asignaciones, inscripción individual y masiva, traslado, retiro.
   - Listo cuando: cada sección tiene docente y estudiantes inscritos.
4. **Asistencia diaria** — módulos 1 (panel), 7 (sin QR) y 8: pasar lista manual, registro, corrección, cierres, justificaciones; pestaña Asistencia de la ficha.
   - Listo cuando: un día completo se registra, cierra solo con el evento y aparece en `v_metricas_*`.
5. **Control actitudinal** — módulo 9 y pestaña Actitudinal de la ficha.
6. **Reportes oficiales** — módulo 10 con exportación y boletín.
7. **Administración** — módulo 12 (mantenimiento, auditoría, usuarios). Puede adelantarse por partes: la auditoría ayuda desde la fase 2.
8. **Analítica** — sincronizador MySQL → Neo4j en el scheduler de Laravel, luego los tableros del módulo 11.
9. **QR** — generación de códigos en la ficha y la pantalla de escaneo.

## Decisiones pendientes

Ocho puntos que la base no resuelve y conviene decidir antes de la fase en que aparecen.

- [ ] **Usuario ↔ docente (fase 1).** No hay vínculo entre la cuenta de Laravel y `Docente_guia`. Propuesta: columna `id_docente` nullable en `users`, fuera del esquema protegido.
- [ ] **¿Quién puede registrar asistencia de días pasados? (fase 4).** `sp_registrar_asistencia` acepta cualquier fecha/hora pasada mientras el día no tenga registro. Propuesta: solo Dirección y Secretaría; el docente, solo el día actual.
- [ ] **Corregir a Presente con justificación aprobada (fase 4).** El SP solo bloquea si la justificación está pendiente; con una aprobada lo permite y luego la auditoría lo marca (control 30). Decidir si la app lo bloquea o si se agrega esa regla al SP.
- [ ] **Anular feriado (fase 2).** No hay procedimiento: se hace con `UPDATE` directo y el cierre de días pasados queda manual. Opción: un `sp_anular_dia_no_laborable` que anule y cierre en una sola transacción.
- [ ] **Documentos de justificación (fase 4).** Solo se guarda una URL. Definir dónde se almacenan (disco local o S3) y que no sean públicos.
- [ ] **Contenido del código QR (fase 9).** `Estudiante` no tiene un token propio; usar `Codigo_personal` es fácil de falsificar. Propuesta: columna `Token_qr` única y regenerable.
- [ ] **Foto del estudiante (fase 9).** La pantalla de escaneo se beneficia de mostrar la foto; no hay columna para ella.
- [ ] **Dónde vive el sincronizador Neo4j (fase 8).** Las sentencias existen, el programa que las ejecuta no está en estos archivos. Propuesta: un comando Artisan programado cada 5–15 minutos.
