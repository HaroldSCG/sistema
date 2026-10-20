# Plantillas de incidencias

Archivos que usa **Control actitudinal > Plantillas de incidencias**. Se
cargan y eliminan desde esa página (botón *Editar formato*); también se
pueden copiar aquí a mano.

- `*.docx` — **Diseños de hoja.** Documentos de Word de **una sola hoja**.
  Su encabezado, pie de página, tamaño de hoja y márgenes son el fondo del
  documento; el texto del cuerpo se reemplaza por el del editor.
- `textos/*.md` — **Texto predeterminado** del documento, en Markdown.
  Los espacios entre corchetes se llenan solos: `[Nombre del Estudiante]`,
  `[Código del Estudiante]`, `[Sección del Estudiante]`, `[Grado]`,
  `[Nivel]`, `[Carrera]`, `[Jornada]`, `[Ciclo escolar]`, `[Docente guía]`,
  `[Fecha]`, `[Fecha de la incidencia]`, `[Categoría de la falta]`,
  `[Reincidencia]` (primera, segunda…), `[Número de reincidencia]`,
  `[Incidencia]`, `[Descripción de la incidencia]`, `[Docente que reporta]`
  y `[Título del motivo]`. `[Motivo]` marca dónde se agrega el texto del
  motivo elegido y `[Firmas]`, dónde van los espacios para firmar (los que
  se marquen en la página; sin la marca, van al final).
- `motivos/*.md` — **Motivos precargados.** Cada motivo empieza con una
  línea `# Título del motivo` (el nombre que se ve en las opciones) y
  debajo va el texto que se agrega al documento. Un archivo puede traer
  varios motivos.

Los archivos predeterminados (`Membrete institucional.docx`,
`textos/Reporte de incidencia.md` y `motivos/Motivos generales.md`, en
`config/plantillas.php`) no se pueden eliminar desde la página; los que se
carguen después, sí. Los `.md` se pueden descargar desde la página para
editarlos y volver a cargarlos.

La carpeta se puede cambiar con `PLANTILLAS_RUTA` en el `.env`. El usuario
del servidor web necesita permiso de escritura en ella para cargar y
eliminar archivos.
