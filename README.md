# Asistencia QR — Plan de módulos v2

Oct 6, 2026 · @harold

## Resumen

Esta versión reemplaza al plan anterior e incorpora las 8 decisiones del 6 de octubre. El sistema queda en 12 módulos y 41 páginas sobre Laravel + Filament; la lógica de negocio sigue en los procedimientos `sp_*`, las reglas en los triggers y los reportes en las vistas `v_*` y en Neo4j. La página de escaneo QR queda para la última fase y usa `Codigo_personal` como contenido del código.

### Principios de implementación

1. **Tres formas de escribir según la tabla.**
   - Catálogos editables (Estudiante, Jornada, Jornada\_dia, Nivel\_academico, Carrera, Grado\_seccion, Categoria\_incidencia\_actitudinal): Resource de Filament con Eloquent.
   - `Docente_guia`: solo la escribe el servicio de usuarios (ver *Usuarios y docentes*); su Resource es de solo lectura.
   - Tablas protegidas, ahora incluida `Dia_no_laborable_jornada`: solo lectura en Eloquent; toda escritura por un `sp_*`.
   - Vistas `v_*`: modelos de solo lectura.
2. **Una capa de servicio para los procedimientos**, con un método por `sp_*`, que convierte `SQLSTATE 45000` en una notificación con el mensaje original.
3. **Nunca un `sp_*` dentro de `DB::transaction()`**: los procedimientos rechazan una transacción abierta. Las escrituras directas a catálogos sí pueden ir en transacción.
4. **Usuario responsable del lado del servidor**: los `p_usuario` se llenan con el correo del usuario autenticado.
5. **Hora del colegio** `America/Guatemala`, igual que `fn_ahora()`.
6. **MySQL para operar, Neo4j para analizar.** Los tableros Neo4j dependen del sincronizador, que queda pendiente.
7. **Permisos reales en la BD**: el usuario `app_asistencia` solo tiene escritura en catálogos y tablas propias de Laravel, y `EXECUTE` en procedimientos.

## Decisiones tomadas

| # | Tema | Decisión | Efecto en el sistema |
| --- | --- | --- | --- |
| 1 | Usuario ↔ docente | Docente no es un rol: cualquier usuario, con cualquier rol, puede ser docente guía o no | `users` de Filament sin cambios; vínculo `Docente_guia.ID_usuario`; módulo Docentes de solo lectura |
| 2 | Registro y corrección manual de asistencia | Solo Administradores y Secretaría; el docente no registra ni corrige | El docente no ve *Pasar lista manual* ni *Corregir* |
| 3 | Justificación aprobada | Aprobarla cambia la asistencia a Presente por sí sola | Cambios en `sp_resolver_justificacion`, en la validación de asistencia y en las métricas |
| 4 | Anular feriado o suspensión | Por procedimiento, que además cierra los días pasados | Nuevo `sp_anular_dia_no_laborable`; sin escritura directa a la tabla |
| 5 | Documentos de justificación | Nube tipo S3, privados | Se guarda la ruta del objeto; se ven con URL firmada temporal |
| 6 | Contenido del QR | `Codigo_personal` | Sin columnas nuevas; falsificación fuera de alcance |
| 7 | Foto del estudiante | Fuera de alcance | La pantalla de escaneo no muestra foto |
| 8 | Sincronizador Neo4j | Se hará después | Fase 8 queda pendiente; tableros Neo4j esperan |

Todas quedaron confirmadas; solo falta decidir el rastro de anulación de feriados (ver Pendientes).

## Usuarios y docentes

Docente guía deja de ser un rol: es una condición que cualquier usuario puede tener o no, guardada en `Docente_guia` con un vínculo a `users.id`. Así un Administrador, una secretaria o una persona sin otro rol puede ser docente, y la tabla `users` de Filament queda sin cambios.

### Tres piezas

| Pieza | Dónde vive | Para qué |
| --- | --- | --- |
| Cuenta | `users` de Filament, sin columnas nuevas | Login: nombre, correo, contraseña |
| Roles | Tablas propias de spatie/laravel-permission (`roles`, `permissions`, `model_has_roles`…) | Superadmin, Administrador, Dirección, Secretaría, Lector QR; un usuario puede tener varios o ninguno |
| Condición de docente | Nueva columna `Docente_guia.ID_usuario` (única, FK a `users.id`) | Un usuario tiene como máximo un docente; un docente pertenece a un solo usuario |

### Permisos efectivos

Lo que un usuario puede hacer = lo que dan sus roles + lo que da ser docente, si su `Docente_guia` está en estado 1. Lo de docente siempre se limita a las secciones con asignación vigente.

- Administrador y docente: ve todo como administrador y, además, sus secciones aparecen como "Mis secciones".
- Solo docente, sin roles: entra con los permisos de docente.
- En Laravel: relación `User::docente()` (hasOne por `ID_usuario`), un helper `esDocenteActivo()` usado por las policies, y `canAccessPanel()` = tiene algún rol o es docente activo.

### Reglas

1. **Superadmin.** Creado por el seeder; no se elimina ni pierde el rol Superadmin.
2. **Formulario de usuario.** Nombre, correo, contraseña, roles (selección múltiple) y la casilla **Es docente guía**. Al marcarla aparecen nombre y apellido por separado (los exige `Docente_guia`; `users.name` se arma como "Nombre Apellido"), código docente, teléfono y fecha de ingreso.
3. **Marcar la casilla.** Si el usuario nunca fue docente, se inserta su `Docente_guia` en estado 1. Si ya lo fue, se reactiva esa misma fila con su historial; las asignaciones anteriores no vuelven.
4. **Editar un usuario docente.** Nombre, apellido, correo (en minúsculas en ambos lados), teléfono y código se copian a su `Docente_guia`.
5. **Desmarcar la casilla.** El docente pasa a estado 2 y el trigger existente termina ayer sus asignaciones vigentes y cancela las programadas; la confirmación lista esas secciones. Los roles no cambian.
6. **Cambiar roles** no toca la condición de docente: son independientes.
7. **Quitar el acceso.** Un usuario sin roles y sin docente activo no puede entrar. No hace falta una columna `activo` en `users`.
8. **Eliminar un usuario.** Solo si nunca fue docente; si lo fue, se le quita el acceso (regla 7). La FK con `RESTRICT` lo garantiza.

Toda esta lógica vive en un solo servicio de Laravel (p. ej. `UsuarioDocenteService`), en una transacción normal (no llama procedimientos). El Resource de Docentes es de solo lectura, así que nada más escribe en `Docente_guia`.

## Roles y permisos

Cuatro roles de gestión más la condición de docente guía, que se suma a cualquier rol (ver *Usuarios y docentes*). Un usuario puede tener varios roles; sus permisos son la suma. El alcance de docente se calcula con `v_asignacion_docente` donde `ID_estado_actual = 1`.

| Acción | Superadmin | Administrador | Dirección | Secretaría | Docente guía (condición) |
| --- | --- | --- | --- | --- | --- |
| Usuarios, roles y condición de docente | Sí | — | — | — | — |
| Configurar año, calendario y estructura | Sí | Sí | — | — | — |
| Anular feriados y cerrar días | Sí | Sí | — | — | — |
| Estudiantes: ficha, inscribir, trasladar, retirar | Sí | Sí | — | Sí | — |
| Asignaciones docentes | Sí | Sí | — | — | — |
| Registrar asistencia manual | Sí | Sí | — | Sí | — |
| Corregir asistencia | Sí | Sí | — | Sí | — |
| Solicitar justificación | Sí | Sí | — | Sí | Sus secciones |
| Resolver justificación | Sí | Sí | Sí | — | — |
| Solicitar incidencia actitudinal | Sí | Sí | Sí | — | Sus secciones |
| Resolver incidencia actitudinal | Sí | Sí | Sí | — | — |
| Ver asistencia, fichas y panel | Sí | Sí | Sí | Sí | Sus secciones |
| Reportes oficiales | Sí | Sí | Sí | Sí | Sus secciones |
| Analítica Neo4j | Sí | Sí | Sí | — | — |
| Mantenimiento y auditoría | Sí | Sí | — | — | — |
| Bitácora | Sí | Sí | — | — | — |

Un quinto rol, **Lector QR**, es una cuenta técnica que solo abre la pantalla de escaneo (fase 9); no se combina con otros roles ni con la condición de docente.

## Mapa de navegación

&#91;embedded content: menú del sistema · 12 módulos, 41 páginas\]

Lo diario va a la izquierda, matrícula y configuración en medio, reportes y sistema a la derecha; cada rol ve solo lo que la matriz de permisos le habilita. En gris, lo que espera fase 9 o el sincronizador.

## Módulos y páginas

Cada página indica qué muestra, qué acciones ofrece y qué objeto de la base usa. Lo marcado *(fase 9)* es de la pantalla QR.

### 1. Panel de inicio

**Panel diario** — primera pantalla de todos los roles; el docente ve solo sus secciones.

- Una tarjeta por jornada: estado del día (no lectivo y su motivo, en registro, terminada, cerrada), inscritos vigentes, presentes, tardes, ausentes, sin registro.
- Secciones sin ninguna captura en una jornada que sí tiene capturas.
- Contadores con enlace: justificaciones pendientes, solicitudes actitudinales pendientes, días lectivos pasados sin cierre.
- BD: `Asistencia` (índice fecha + estado), `v_historial_estudiante`, `Cierre_asistencia`, `fn_motivo_dia_no_lectivo`.

### 2. Calendario académico

**Años académicos** — `Ciclo_escolar` con, por jornada, cuántos bimestres tienen fechas (0/4 a 4/4).

- *Crear año* → `sp_crear_anio_academico`. Sin editar ni eliminar.
- *Reparar filas de jornadas* → `sp_generar_periodos_jornada`.

**Bimestres por jornada** — selector de año; matriz jornada × B1–B4.

- Formulario de 8 fechas; el inicio de cada bimestre se autocompleta con el día siguiente al fin del anterior → `sp_configurar_bimestres_jornada`.

**Feriados y suspensiones** — calendario mensual por jornada + tabla de `Dia_no_laborable_jornada` (vigentes y anulados).

- *Registrar* (una jornada o todas) → `sp_registrar_dia_no_laborable`. Si la fecha ya tiene asistencias, se advierte antes de guardar.
- *Anular* (una jornada o todas, con motivo) → `sp_anular_dia_no_laborable`. El resultado indica cuántas ausencias generó al cerrar los días pasados que quedaron lectivos.

**Jornadas** — Resource de `Jornada` + `Jornada_dia`: horas, tolerancia, anticipación, días hábiles; vista previa de la ventana (abre, Presente hasta, Tarde hasta, cierre). Aviso al cambiar el horario: no recalcula asistencias pasadas.

### 3. Estructura académica

**Niveles** — los 4 fijos; solo se edita el nombre.

**Carreras** — Resource; activar/inactivar en lugar de eliminar.

**Secciones** — `Grado_seccion` filtrable por año, nivel, jornada, carrera.

- Columnas: texto legible (`fn_texto_grado_seccion`), jornada, docente vigente, inscritos vigentes.
- Formulario: grado según nivel (DIV muestra 4to–6to), carrera visible solo en DIV; campos estructurales bloqueados si la sección ya tiene estudiantes o docentes.
- *Copiar secciones al año siguiente*.

**Detalle de sección** — pestañas Estudiantes, Docentes, Asistencia (`v_metricas_asistencia_seccion`), Actitudinal.

### 4. Estudiantes

**Listado** — código, nombre, estado, sección y jornada vigentes. *Desactivar* solo sin inscripción abierta; si la hay, lleva a *Retirar*.

**Ficha del estudiante** — la página central.

- Encabezado: datos, sección vigente, punteo del bimestre, % de asistencia del año.
- Pestañas: Inscripciones (línea de tiempo), Asistencia (calendario por color + `v_metricas_asistencia_estudiante`), Justificaciones, Actitudinal (`v_resumen_actitudinal` + bitácora), Código QR *(fase 9)*: QR imprimible con `Codigo_personal`.
- Acciones: *Inscribir* → `sp_inscribir_estudiante`; *Trasladar* → `sp_trasladar_estudiante`; *Retirar* → `sp_retirar_estudiante`.

**Inscripción masiva** — sección, fecha y varios estudiantes; llama `sp_inscribir_estudiante` uno por uno y muestra el resultado de cada uno.

### 5. Docentes guía

**Listado** — solo lectura: código, nombre, correo, estado, secciones vigentes, usuario vinculado y sus roles. No hay *Crear* ni *Editar*: un docente nace al marcar *Es docente guía* en Usuarios y se desactiva al desmarcarla.

**Ficha del docente** — datos + historial de asignaciones desde `v_asignacion_docente`.

### 6. Asignación docente

**Tablero de asignaciones** — por año: una fila por sección con docente vigente, docente programado y estado; secciones sin docente resaltadas. Los selectores solo ofrecen docentes en estado 1.

- *Asignar* → `sp_asignar_docente`; *Cambiar docente* → `sp_cambiar_docente`; *Quitar* → `sp_quitar_docente`; *Cancelar programada* → `sp_cancelar_asignacion_docente`.
- Cada fila se expande en la línea de tiempo de la sección.

### 7. Asistencia

**Pasar lista manual** — solo Administradores y Secretaría. Sección y fecha (hoy por defecto, se permiten días pasados).

- Inscritos vigentes en esa fecha con su registro actual o *Sin registro*.
- *Marcar llegada* con hora → `sp_registrar_asistencia` con método `Manual`; el SP decide Presente o Tarde y la página muestra la ventana de la jornada.
- Con registro existente el botón cambia a *Corregir*; un día no lectivo se muestra bloqueado con su motivo.

**Registro de asistencia** — `v_asistencia_detalle` con filtros por fechas, jornada, sección, estudiante, estado, método, corregida, justificada; exportar a Excel. El docente solo ve sus secciones y no tiene acciones de registro.

**Corregir asistencia** — solo Administradores y Secretaría. Modal: hora (vacía = Ausente), observación y motivo → `sp_corregir_asistencia`. Si hay una justificación pendiente y la hora daría Presente, el SP lo rechaza: primero se resuelve la justificación. Las asistencias que pasaron a Presente por justificación muestran ese origen en su historial de corrección.

**Cierres de asistencia** — `Cierre_asistencia` por jornada y fecha; días lectivos pasados sin cierre con *Cerrar día* → `sp_cerrar_asistencia_dia`; *Ejecutar cierre pendiente* → `sp_cerrar_asistencia_pendiente`.

**Escaneo QR** *(fase 9)* — kiosco con lector o cámara; lee `Codigo_personal`, busca al estudiante y llama `sp_registrar_asistencia` con método `QR`. Muestra en grande nombre, sección y estado resultante (sin foto), con sonido de éxito o error.

### 8. Justificaciones

**Solicitar justificación** — desde el registro o la ficha, solo en Ausente o Tarde sin justificación activa.

- Tipo, descripción y documento de respaldo. El archivo se sube a un bucket S3 privado; en `Documento_respaldo_url` se guarda la ruta del objeto, nunca una URL pública → `sp_solicitar_justificacion`.
- Ver el documento genera una URL firmada que vence en minutos, solo para usuarios con permiso.

**Bandeja de pendientes** — ordenada por fecha de registro; estudiante, sección, asistencia, tipo, documento, días de espera → `sp_resolver_justificacion`.

- *Aprobar* cambia la asistencia a Presente en la misma transacción; el botón lo advierte ("La ausencia del 12/03 quedará como Presente").
- *Rechazar* exige comentario y deja la asistencia como está.

**Historial** — todas, con filtros por estado, fecha, sección y quién resolvió.

### 9. Control actitudinal

**Categorías** — Resource: nombre, severidad, suma/resta (derivado), puntos mínimo y máximo, estado; severidad bloqueada si ya tiene solicitudes.

**Nueva incidencia** — estudiante, categoría (muestra su rango; puntos fijos se llenan solos), fecha, descripción. Muestra el punteo actual del bimestre y advierte si al aprobar saldría de 0–10 → `sp_solicitar_incidencia_actitudinal`.

**Bandeja de solicitudes** — pendientes por fecha; *Aprobar* o *Rechazar* (comentario obligatorio) → `sp_resolver_incidencia_actitudinal`.

**Punteos por sección** — `v_resumen_actitudinal` por año, bimestre y sección; clic abre la bitácora del estudiante; pestaña anual con `v_resumen_actitudinal_anual`. Acción de administrador *Inicializar bimestre* → `sp_inicializar_actitudinal_periodo`.

### 10. Reportes oficiales (MySQL)

**Exportar reportes** (Reportes > Exportar reportes) — asistencia y control actitudinal por estudiante, sección, nivel académico o carrera. Se filtra por año, bimestre, jornada y por varios niveles, carreras, secciones o estudiantes a la vez (vacío = todos), con la opción de desglosar por bimestre. Las tablas salen de MySQL (`v_asistencia_detalle`, `v_resumen_actitudinal`); las gráficas salen de Neo4j y solo se pueden incluir si Neo4j responde. El reporte se abre en otra pestaña, repartido en hojas carta, oficio o A4 (vertical u horizontal), con botones *Imprimir* y *Descargar PDF*; *Descargar Excel* (en la página y en el reporte) baja las mismas tablas en un .xlsx, una hoja por tabla, con los números como números (sin gráficas). Los docentes guía sacan reportes por estudiante o por sección, solo de sus secciones. El encabezado (nombre del colegio, texto y logo) se cambia en la misma página y se guarda: el texto en `storage/app/reportes/encabezado.json` y el logo en `public/img/reportes`.

Exportables a Excel y PDF, calculados solo con días cerrados y sin feriado.

- **Asistencia por estudiante, sección, grado y jornada** — `v_metricas_asistencia_*`.
- **Resumen actitudinal** — bimestral y anual.
- **Boletín del estudiante** — asistencia y punteo por bimestre, justificaciones e incidencias graves; impresión por sección.
- **Listado de inscritos** — por sección y fecha de corte, con altas, traslados y retiros.

### 11. Analítica (Neo4j)

Depende del sincronizador (pendiente). Barra de filtros común: periodo, jornada, nivel, grado, sección, carrera, estudiante, nivel de agrupación y periodo de agrupación.

- **Asistencia** — `asistencia_metricas`.
- **Incidencias** — `incidencias_metricas`, `incidencias_variacion`, `distribucion_estudiantes_incidencias`, `dias_sin_incidencias`.
- **Punteo actitudinal** — `punteo_actitudinal`, `patron_cambio_punteo`.
- **Alertas** — `patron_asistencia_alta`, `patron_reincidencia`, `patron_concentracion_incidencias`.
- **Relación asistencia–conducta** — `relacion_*`, `patron_incidencias_vs_asistencia`.
- **Similitud** — `patron_estudiantes_similares`, `patron_secciones_similares`.
- **Calidad de datos** — `calidad_cobertura`, `calidad_sin_capturas`, `calidad_dias_sin_cierre`.

### 12. Administración

**Usuarios y roles** — solo Superadmin.

- Listado: nombre, correo, roles, docente guía (sí/no y estado), con acceso o sin acceso.
- Formulario: nombre, correo, contraseña, roles (selección múltiple) y casilla *Es docente guía*; al marcarla aparecen nombre, apellido, código docente, teléfono y fecha de ingreso.
- Desmarcar la casilla muestra antes qué asignaciones se cerrarán o cancelarán.
- *Quitar acceso* retira los roles y desmarca la condición de docente.
- El Superadmin aparece sin acciones de eliminar ni de quitarle su rol.

**Mantenimiento** — estado del `event_scheduler`, último cierre y último mantenimiento; *Ejecutar mantenimiento* → `sp_mantenimiento`.

**Auditoría de consistencia** — `sp_auditoria_consistencia`: los 31 controles en OK o REVISAR, cada uno con enlace a la página donde se corrige.

**Sincronización Neo4j** *(pendiente)* — marcas de agua por paso, última ejecución y botones de sincronización incremental y completa.

**Respaldos** — Superadmin y Administrador. Lista de respaldos con *Crear respaldo ahora*, *Descargar* y *Eliminar*. Cada respaldo es un `.zip` con la base completa (`mysqldump` con procedimientos, funciones, triggers, eventos y vistas), `designs/`, `storage/app`, `public/img/reportes` y el `.env`. Se crea solo cada día a `RESPALDOS_HORA` (requiere `php artisan schedule:run` cada minuto) y se conservan los `RESPALDOS_CONSERVAR` más recientes. Restaurar solo desde la consola: `php artisan respaldo:restaurar <archivo>` (opciones `--usuario=root`, `--solo-base`, `--con-env`); antes guarda un respaldo del estado actual. Neo4j no se respalda: después de restaurar, `php artisan neo4j:sincronizar --desde-cero`.

**Bitácora** — Superadmin y Administrador. Los movimientos en orden cronológico, en tres apartados, cada uno con fecha, hora, usuario y un comentario con los datos del movimiento:

- *Administración y docentes*: usuarios creados, modificados, desactivados o eliminados; docentes agregados, cambiados o quitados de una sección; incidencias y justificaciones solicitadas, aprobadas o rechazadas; calendario, estructura, cierres de día e inicios de sesión.
- *Estudiantes*: altas, cambios de datos o de estado, eliminaciones, inscripciones, cambios de sección, retiros, cambios del punteo actitudinal por incidencias y asistencias corregidas o justificadas.
- *Sistema*: errores de la aplicación y de la base de datos (con el lugar y la pila), errores de la consola del navegador, códigos QR no reconocidos, fallas de cámara, asistencias que no se pudieron registrar, operaciones rechazadas por la base, cargas de Excel con fallas, Neo4j, mantenimiento y accesos fallidos.

Filtros por fechas, tipo de registro, usuario y, en Sistema, gravedad. La tabla `bitacora` es de Laravel (`php artisan migrate`) y la escribe `App\Support\Bitacora`, que nunca interrumpe la operación: si MySQL no responde, la fila espera en `storage/logs/bitacora-pendiente.jsonl` y se guarda con su hora original en cuanto la base vuelve.

## Cambios requeridos en la base de datos

Ocho cambios. Ninguno borra datos; los de la decisión 3 cambian cómo se cuentan las ausencias justificadas.

1. **Nuevo `sp_anular_dia_no_laborable(p_id_jornada, p_fecha, p_usuario)`** — mismo patrón que los demás `sp_*`.
   - `p_id_jornada` NULL = todas las jornadas con ese día vigente; error si no hay ninguno.
   - Pone `Estado = 2` en las filas afectadas.
   - Por cada jornada: si la fecha ya pasó (o es hoy y ya llegó `Hora_fin`), ahora es lectiva y no tiene cierre → `prv_cerrar_asistencia_dia`.
   - Devuelve jornadas anuladas y ausencias generadas. Si se aprueba el rastro (Pendientes), recibe además `p_motivo`.
2. **Proteger `Dia_no_laborable_jornada`** — `prv_exigir_contexto` en sus triggers de insertar y actualizar, un trigger que bloquee el borrado, y quitarla del `GRANT` de escritura.
3. **Aprobar justificación = Presente.** En `sp_resolver_justificacion`, al aprobar y en la misma transacción:
   - Primero marca la justificación como aprobada; luego actualiza la asistencia a `ID_estado = 1`.
   - `Hora`: se conserva la real si era Tarde; si era Ausente se usa `Hora_inicio` de la jornada (Presente exige hora).
   - `Metodo_registro` `Sistema` pasa a `Manual` (el CHECK solo permite `Sistema` en Ausente).
   - Llena `Usuario_correccion`, `Fecha_correccion` y `Motivo_correccion` = "Justificación aprobada #N (antes: Ausente/Tarde)", así queda el estado original.
   - Se mantiene el error actual si la asistencia ya fue corregida a Presente antes de resolver: no hay ausencia que justificar.
4. **Validación de asistencia** — `prv_validar_asistencia` deja de exigir que un Presente coincida con su hora cuando la asistencia tiene una justificación aprobada. El control 24 de la auditoría excluye esas asistencias.
5. **Auditoría** — control 30 pasa a vigilar solo justificaciones pendientes sobre asistencias Presente. Control nuevo: justificaciones aprobadas cuya asistencia ya no está en Presente (corregida después).
6. **Métricas** — `Ausencias_justificadas` y `Tardes_justificadas` de `v_metricas_asistencia_estudiante` quedarían siempre en 0; se reemplazan por `Presentes_por_justificacion` (Presente con justificación aprobada). Mismo cambio en `asistencia_metricas` de Neo4j y en sus pruebas.
7. **Vínculo usuario–docente** — columna `Docente_guia.ID_usuario BIGINT UNSIGNED NULL`, `UNIQUE`. La FK a `users.id` (`RESTRICT`) la crea una migración de Laravel, porque `users` aún no existe cuando corre el script SQL. `trg_docente_bu` impide cambiarla una vez asignada.
8. **Tablas de Laravel** — `users` sin cambios; tablas de spatie/laravel-permission, sesiones, caché y colas. El `GRANT` de `app_asistencia` no las incluye: agregarles `INSERT, UPDATE, DELETE`. Las migraciones corren con un usuario administrador.

## Fases de implementación

Nueve fases en el orden que impone la base; cada una termina con algo usable.

1. **Cimientos y usuarios** — Laravel + Filament, conexión, zona horaria, roles, seeder del Superadmin, capa de servicio de procedimientos, cambios de BD 1–5, módulo Usuarios con la sincronización de docentes.
   - Listo cuando: marcar Es docente guía en cualquier usuario crea o reactiva su `Docente_guia`, y desmarcarla lo deja en estado 2, sin tocar sus roles.
2. **Configuración del año** — módulos 2 y 3, con feriados por `sp_registrar_dia_no_laborable` y `sp_anular_dia_no_laborable`.
   - Listo cuando: existe un año con 4 bimestres por jornada y sus secciones.
3. **Personas y matrícula** — módulos 4, 5 y 6.
   - Listo cuando: cada sección tiene docente y estudiantes inscritos.
4. **Asistencia diaria** — panel, módulo 7 sin QR, módulo 8 con el bucket S3.
   - Listo cuando: un día se registra, cierra solo con el evento y aparece en `v_metricas_*`.
5. **Control actitudinal** — módulo 9.
6. **Reportes oficiales** — módulo 10.
7. **Administración** — mantenimiento y auditoría (la auditoría puede adelantarse a la fase 2).
8. **Analítica** *(pendiente)* — sincronizador MySQL → Neo4j y módulo 11.
9. **QR** — QR imprimible con `Codigo_personal` en la ficha y pantalla de escaneo.

## Pendientes

- [ ] **Sincronizador Neo4j** — programa que ejecute `neo4j_sincronizacion.cypher` con marcas de agua; propuesta: comando Artisan programado cada 5–15 minutos. Antes de la fase 8.
- [ ] **Proveedor de almacenamiento S3** — AWS S3, Cloudflare R2, DigitalOcean Spaces u otro compatible; bucket privado. Antes de la fase 4.

Un rol por usuario — confirmar; Un usuario pudiera ser Administrador y Docente a la vez, la regla pasa a "tiene el rol Docente entre sus roles".
