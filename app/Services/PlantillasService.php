<?php

namespace App\Services;

use App\Filament\Resources\CategoriaIncidenciaResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Archivos y datos del módulo Plantillas de incidencias. En la carpeta de
 * config('plantillas.ruta') (designs/) viven los diseños de hoja (.docx de
 * una página: su encabezado y pie son el fondo del documento), el texto
 * predeterminado en textos/*.md y los motivos precargados en motivos/*.md
 * (cada "# Título" es un motivo y lo que sigue, su texto). También arma
 * los datos del estudiante y de la solicitud que llenan los espacios
 * [Nombre del Estudiante], [Jornada], etc.
 */
class PlantillasService
{
    /** Severidades que son faltas (Reconocimiento suma puntos: no lleva documento). */
    public const FALTAS = ['MENOR', 'MODERADA', 'GRAVE'];

    /**
     * Espacios que se llenan solos. La primera etiqueta es la que se usa en
     * los textos de ejemplo; las demás también se reconocen. Se comparan sin
     * mayúsculas ni tildes. "motivo" no es un dato: marca dónde va el texto
     * del motivo elegido.
     */
    public const CAMPOS = [
        'nombre' => ['Nombre del Estudiante', 'Nombre del alumno', 'Nombre completo', 'Estudiante', 'Alumno'],
        'codigo' => ['Código del Estudiante', 'Código personal', 'Código'],
        'seccion' => ['Sección del Estudiante', 'Grado y sección', 'Sección'],
        'grado' => ['Grado'],
        'nivel' => ['Nivel', 'Nivel académico'],
        'carrera' => ['Carrera'],
        'jornada' => ['Jornada'],
        'ciclo' => ['Ciclo escolar', 'Ciclo', 'Año'],
        'docente_guia' => ['Docente guía', 'Docente guia'],
        'fecha' => ['Fecha', 'Fecha actual', 'Fecha de hoy'],
        'fecha_incidencia' => ['Fecha de la incidencia'],
        'categoria' => ['Categoría de la falta', 'Categoría', 'Tipo de falta'],
        'reincidencia' => ['Reincidencia'],
        'reincidencia_numero' => ['Número de reincidencia'],
        'incidencia' => ['Incidencia', 'Nombre de la incidencia'],
        'descripcion' => ['Descripción de la incidencia', 'Descripción'],
        'solicitante' => ['Docente que reporta', 'Reportado por', 'Solicitante'],
        'motivo_titulo' => ['Título del motivo'],
        'motivo' => ['Motivo', 'Motivo de la incidencia'],
        'firmas' => ['Firmas', 'Espacio para firmas'],
        // Suspensión (apartado "Incluir información de la suspensión"). "suspension"
        // no es un dato: marca dónde va el párrafo de la suspensión.
        'suspension' => ['Suspensión', 'Información de la suspensión'],
        'suspension_inicio' => ['Inicio de la suspensión', 'Fecha de inicio de la suspensión'],
        'suspension_fin' => ['Fin de la suspensión', 'Fecha de fin de la suspensión'],
        'suspension_dias' => ['Días de suspensión', 'Días suspendido'],
        'suspension_regreso' => ['Regreso a clases', 'Fecha de regreso'],
        'suspension_motivo' => ['Motivo de la suspensión', 'Comentario de la suspensión'],
    ];

    /** Firmas que se pueden marcar; el espacio de cada una solo aparece si está marcada. */
    public const FIRMAS = [
        'estudiante' => 'Firma del estudiante',
        'encargado' => 'Firma del padre, madre o encargado',
        'docente' => 'Firma del docente que reporta',
        'direccion' => 'Dirección',
    ];

    public const FIRMAS_INICIALES = ['estudiante', 'encargado', 'direccion'];

    /** Tamaños de hoja en twips (1/1440 de pulgada). "diseno" usa el del Word. */
    public const HOJAS = [
        'diseno' => ['nombre' => 'La del diseño de Word', 'ancho' => null, 'alto' => null],
        'carta' => ['nombre' => 'Carta (21.6 × 27.9 cm)', 'ancho' => 12240, 'alto' => 15840],
        'oficio' => ['nombre' => 'Oficio (21.6 × 33 cm)', 'ancho' => 12240, 'alto' => 18720],
        'legal' => ['nombre' => 'Legal (21.6 × 35.6 cm)', 'ancho' => 12240, 'alto' => 20160],
        'a4' => ['nombre' => 'A4 (21 × 29.7 cm)', 'ancho' => 11906, 'alto' => 16838],
    ];

    /** Fuentes que ofrece Editar formato. */
    public const FUENTES = ['Arial', 'Calibri', 'Cambria', 'Candara', 'Century Gothic', 'Garamond', 'Georgia', 'Tahoma', 'Times New Roman', 'Trebuchet MS', 'Verdana'];

    public function ruta(string $sub = ''): string
    {
        $base = rtrim((string) config('plantillas.ruta', base_path('designs')), '/\\');

        return $sub === '' ? $base : $base.DIRECTORY_SEPARATOR.$sub;
    }

    // ---------------------------------------------------------------------
    // Diseños de hoja (.docx)
    // ---------------------------------------------------------------------

    /** Es uno de los archivos predeterminados de config('plantillas.predeterminados'), que no se eliminan. */
    public function esPredeterminado(string $tipo, string $archivo): bool
    {
        $relativa = $tipo === 'disenos' ? $archivo : "{$tipo}/{$archivo}";

        return in_array($relativa, (array) config('plantillas.predeterminados', []), true);
    }

    /** @return list<array{archivo: string, nombre: string, version: int, predeterminado: bool}> */
    public function disenos(): array
    {
        return collect(glob($this->ruta().DIRECTORY_SEPARATOR.'*.docx') ?: [])
            ->reject(fn (string $ruta) => str_starts_with(basename($ruta), '~$'))
            ->map(fn (string $ruta) => [
                'archivo' => basename($ruta),
                'nombre' => pathinfo($ruta, PATHINFO_FILENAME),
                'version' => (int) filemtime($ruta),
                'predeterminado' => $this->esPredeterminado('disenos', basename($ruta)),
            ])
            // El predeterminado primero; los demás por nombre.
            ->sortBy([['predeterminado', 'desc'], fn ($x, $y) => strnatcasecmp($x['nombre'], $y['nombre'])])
            ->values()
            ->all();
    }

    /** Ruta absoluta de un diseño existente, o null si el nombre no es válido. */
    public function rutaDiseno(?string $archivo): ?string
    {
        if (blank($archivo) || $archivo !== basename($archivo) || strtolower(pathinfo($archivo, PATHINFO_EXTENSION)) !== 'docx') {
            return null;
        }

        $ruta = $this->ruta().DIRECTORY_SEPARATOR.$archivo;

        return is_file($ruta) ? $ruta : null;
    }

    /**
     * Valida y copia un .docx a designs/. Devuelve el nombre con que quedó.
     *
     * @throws RuntimeException con el motivo, para mostrarlo tal cual
     */
    public function guardarDiseno(UploadedFile $archivo): string
    {
        if (strtolower($archivo->getClientOriginalExtension()) !== 'docx') {
            throw new RuntimeException('El diseño debe ser un documento de Word (.docx). Si es .doc, ábralo en Word y guárdelo como .docx.');
        }

        if ($archivo->getSize() > config('plantillas.max_kb.docx') * 1024) {
            throw new RuntimeException('El documento pesa más de '.(int) (config('plantillas.max_kb.docx') / 1024).' MB.');
        }

        if ($error = $this->errorDocx($archivo->getRealPath())) {
            throw new RuntimeException($error);
        }

        return $this->copiar($archivo, $this->ruta(), 'docx');
    }

    /**
     * Por qué el .docx no sirve de diseño, o null si sirve: debe abrir, no
     * traer macros y tener una sola hoja. Word guarda cuántas páginas tenía
     * el documento en docProps/app.xml; además se buscan saltos de página
     * y de sección en el cuerpo, por si otro programa no guardó ese dato.
     */
    public function errorDocx(string $ruta): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($ruta, ZipArchive::RDONLY) !== true) {
            return 'El archivo no es un documento de Word válido o está dañado.';
        }

        try {
            $tipos = $zip->getFromName('[Content_Types].xml');
            $documento = $zip->getFromName('word/document.xml');

            if ($tipos === false || $documento === false) {
                return 'El archivo no es un documento de Word válido o está dañado.';
            }

            if (str_contains($tipos, 'macroEnabled') || $zip->locateName('word/vbaProject.bin') !== false) {
                return 'El documento trae macros. Guárdelo como "Documento de Word (.docx)" sin macros.';
            }

            $app = $zip->getFromName('docProps/app.xml');
            if ($app !== false && preg_match('/<(?:\w+:)?Pages>\s*(\d+)\s*</', $app, $m) && (int) $m[1] > 1) {
                return "El documento tiene {$m[1]} hojas. El diseño debe tener una sola hoja.";
            }

            $saltos = preg_match_all('/<w:br\b[^>]*w:type="page"/', $documento)
                + preg_match_all('/<w:pageBreakBefore\b(?![^>]*w:val="(?:0|false|off)")/', $documento)
                + preg_match_all('/<w:lastRenderedPageBreak\b/', $documento);
            $secciones = preg_match_all('/<w:sectPr\b/', $documento);

            if ($saltos > 0 || $secciones > 1) {
                return 'El documento tiene más de una hoja (saltos de página o de sección). El diseño debe tener una sola hoja.';
            }

            return null;
        } finally {
            $zip->close();
        }
    }

    public function eliminarDiseno(string $archivo): void
    {
        $ruta = $this->rutaDiseno($archivo) ?? throw new RuntimeException('Ese diseño ya no existe.');

        if ($this->esPredeterminado('disenos', $archivo)) {
            throw new RuntimeException('Es el diseño predeterminado: no se puede eliminar.');
        }

        if (! @unlink($ruta)) {
            throw new RuntimeException('No se pudo eliminar el archivo. Revise los permisos de la carpeta designs.');
        }
    }

    // ---------------------------------------------------------------------
    // Markdown: texto predeterminado y motivos
    // ---------------------------------------------------------------------

    /** @return list<array{archivo: string, nombre: string, predeterminado: bool, html: string}> */
    public function textos(): array
    {
        return array_map(fn (string $ruta) => [
            'archivo' => basename($ruta),
            'nombre' => pathinfo($ruta, PATHINFO_FILENAME),
            'predeterminado' => $this->esPredeterminado('textos', basename($ruta)),
            'html' => $this->html((string) file_get_contents($ruta)),
        ], $this->markdowns('textos'));
    }

    /** @return list<array{archivo: string, nombre: string, predeterminado: bool, motivos: list<array{titulo: string, html: string}>}> */
    public function motivos(): array
    {
        return array_map(fn (string $ruta) => [
            'archivo' => basename($ruta),
            'nombre' => pathinfo($ruta, PATHINFO_FILENAME),
            'predeterminado' => $this->esPredeterminado('motivos', basename($ruta)),
            'motivos' => $this->separarMotivos((string) file_get_contents($ruta)),
        ], $this->markdowns('motivos'));
    }

    /**
     * Cada encabezado "# Título" abre un motivo; su texto llega hasta el
     * siguiente "# ". Lo que esté antes del primer título se ignora.
     *
     * @return list<array{titulo: string, html: string}>
     */
    public function separarMotivos(string $markdown): array
    {
        $motivos = [];
        $actual = null;
        $cerco = false;

        foreach (preg_split('/\R/u', $this->sinBom($markdown)) as $linea) {
            if (preg_match('/^\s*(```|~~~)/', $linea)) {
                $cerco = ! $cerco;
            }

            if (! $cerco && preg_match('/^#\s+(.+?)\s*#*\s*$/u', $linea, $m)) {
                if ($actual) {
                    $motivos[] = $actual;
                }
                $actual = ['titulo' => trim($m[1]), 'md' => ''];

                continue;
            }

            if ($actual) {
                $actual['md'] .= $linea."\n";
            }
        }

        if ($actual) {
            $motivos[] = $actual;
        }

        return array_values(array_map(fn (array $m) => ['titulo' => $m['titulo'], 'html' => $this->html(trim($m['md']))], $motivos));
    }

    /**
     * @param  'textos'|'motivos'  $tipo
     *
     * @throws RuntimeException
     */
    public function guardarMarkdown(string $tipo, UploadedFile $archivo): string
    {
        if (! in_array(strtolower($archivo->getClientOriginalExtension()), ['md', 'markdown', 'txt'], true)) {
            throw new RuntimeException('El archivo debe ser Markdown (.md).');
        }

        if ($archivo->getSize() > config('plantillas.max_kb.md') * 1024) {
            throw new RuntimeException('El archivo pesa más de '.config('plantillas.max_kb.md').' KB.');
        }

        $contenido = (string) file_get_contents($archivo->getRealPath());

        if (! mb_check_encoding($contenido, 'UTF-8')) {
            throw new RuntimeException('El archivo no está en UTF-8. Guárdelo con codificación UTF-8 e inténtelo de nuevo.');
        }

        if (trim($this->sinBom($contenido)) === '') {
            throw new RuntimeException('El archivo está vacío.');
        }

        if ($tipo === 'motivos' && $this->separarMotivos($contenido) === []) {
            throw new RuntimeException('No se encontró ningún motivo. Cada motivo empieza con una línea "# Título del motivo" y debajo va su texto.');
        }

        return $this->copiar($archivo, $this->ruta($tipo), 'md');
    }

    /** Ruta absoluta de un .md existente de textos/ o motivos/, o null si el nombre no es válido. */
    public function rutaMarkdown(string $tipo, ?string $archivo): ?string
    {
        if (! in_array($tipo, ['textos', 'motivos'], true) || blank($archivo) || $archivo !== basename($archivo)
            || strtolower(pathinfo($archivo, PATHINFO_EXTENSION)) !== 'md') {
            return null;
        }

        $ruta = $this->ruta($tipo).DIRECTORY_SEPARATOR.$archivo;

        return is_file($ruta) ? $ruta : null;
    }

    /** @param  'textos'|'motivos'  $tipo */
    public function eliminarMarkdown(string $tipo, string $archivo): void
    {
        $ruta = $this->rutaMarkdown($tipo, $archivo) ?? throw new RuntimeException('Ese archivo ya no existe.');

        if ($this->esPredeterminado($tipo, $archivo)) {
            throw new RuntimeException('Es el archivo predeterminado: no se puede eliminar. Puede descargarlo, editarlo y cargarlo como uno nuevo.');
        }

        if (! @unlink($ruta)) {
            throw new RuntimeException('No se pudo eliminar el archivo. Revise los permisos de la carpeta designs.');
        }
    }

    /** Markdown → HTML sin HTML crudo ni enlaces peligrosos. */
    public function html(string $markdown): string
    {
        return trim(Str::markdown($this->sinBom($markdown), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]));
    }

    /** @return list<string> */
    protected function markdowns(string $tipo): array
    {
        $rutas = glob($this->ruta($tipo).DIRECTORY_SEPARATOR.'*.md') ?: [];

        // El predeterminado primero (es el que se usa si no se eligió otro); los demás por nombre.
        usort($rutas, fn ($x, $y) => [! $this->esPredeterminado($tipo, basename($x)), mb_strtolower(basename($x))]
            <=> [! $this->esPredeterminado($tipo, basename($y)), mb_strtolower(basename($y))]);

        return $rutas;
    }

    protected function sinBom(string $texto): string
    {
        return str_starts_with($texto, "\xEF\xBB\xBF") ? substr($texto, 3) : $texto;
    }

    /** Copia el archivo con un nombre limpio que no pise a otro. */
    protected function copiar(UploadedFile $archivo, string $carpeta, string $extension): string
    {
        if (! is_dir($carpeta) && ! @mkdir($carpeta, 0775, true)) {
            throw new RuntimeException('No se pudo crear la carpeta '.basename($carpeta).'.');
        }

        $base = trim(preg_replace('/[^\pL\pN ._()-]+/u', '', pathinfo($archivo->getClientOriginalName(), PATHINFO_FILENAME)) ?? '', ' .');
        $base = mb_substr($base !== '' ? $base : 'archivo', 0, 80);
        $nombre = "{$base}.{$extension}";

        for ($i = 2; is_file($carpeta.DIRECTORY_SEPARATOR.$nombre); $i++) {
            $nombre = "{$base} ({$i}).{$extension}";
        }

        if (! @copy($archivo->getRealPath(), $carpeta.DIRECTORY_SEPARATOR.$nombre)) {
            throw new RuntimeException('No se pudo guardar el archivo. Revise los permisos de la carpeta designs.');
        }

        return $nombre;
    }

    // ---------------------------------------------------------------------
    // Preferencias de formato de cada usuario
    // ---------------------------------------------------------------------

    /** @return array{formato: array<string, mixed>, hoja: string, firmas: list<string>}|null */
    public function preferencias(int $idUsuario): ?array
    {
        $ruta = "plantillas/preferencias/{$idUsuario}.json";
        $datos = Storage::disk('local')->exists($ruta) ? json_decode((string) Storage::disk('local')->get($ruta), true) : null;

        return is_array($datos) ? $this->limpiarPreferencias($datos) : null;
    }

    /**
     * Guarda fuente, tamaño, alineación, espaciado, sangría, tamaño de hoja y
     * firmas marcadas. Devuelve lo guardado, ya validado.
     *
     * @param  array<string, mixed>  $preferencias
     * @return array{formato: array<string, mixed>, hoja: string, firmas: list<string>}
     */
    public function guardarPreferencias(int $idUsuario, array $preferencias): array
    {
        $limpias = $this->limpiarPreferencias($preferencias);
        Storage::disk('local')->put("plantillas/preferencias/{$idUsuario}.json", json_encode($limpias, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $limpias;
    }

    /**
     * Solo valores que el editor ofrece; lo demás vuelve a su valor inicial.
     *
     * @param  array<string, mixed>  $p
     * @return array{formato: array<string, mixed>, hoja: string, firmas: list<string>}
     */
    public function limpiarPreferencias(array $p): array
    {
        $f = is_array($p['formato'] ?? null) ? $p['formato'] : [];
        $elegir = fn ($valor, array $opciones, $inicial) => in_array((float) $valor, $opciones, true) ? (float) $valor : $inicial;

        return [
            'formato' => [
                'fuente' => in_array($f['fuente'] ?? null, self::FUENTES, true) ? $f['fuente'] : 'Arial',
                'tamano' => $elegir($f['tamano'] ?? null, [9.0, 10.0, 10.5, 11.0, 12.0, 13.0, 14.0, 16.0], 12.0),
                'interlineado' => $elegir($f['interlineado'] ?? null, [1.0, 1.15, 1.5, 2.0], 1.15),
                'espacio' => $elegir($f['espacio'] ?? null, [0.0, 4.0, 6.0, 8.0, 10.0, 12.0], 8.0),
                'alineacion' => in_array($f['alineacion'] ?? null, ['justify', 'left'], true) ? $f['alineacion'] : 'justify',
                'sangria' => $elegir($f['sangria'] ?? null, [0.0, 0.63, 1.25], 0.0),
            ],
            'hoja' => array_key_exists($p['hoja'] ?? '', self::HOJAS) ? $p['hoja'] : 'diseno',
            'firmas' => is_array($p['firmas'] ?? null)
                ? array_values(array_intersect(array_keys(self::FIRMAS), $p['firmas']))
                : self::FIRMAS_INICIALES,
        ];
    }

    // ---------------------------------------------------------------------
    // Datos que llenan los espacios
    // ---------------------------------------------------------------------

    /**
     * Estudiantes cuyo nombre, apellido o código contiene todas las
     * palabras buscadas, con su inscripción más reciente.
     *
     * @return list<array{id: int, nombre: string, codigo: string, seccion: ?string, jornada: ?string, activo: bool}>
     */
    public function buscarEstudiantes(string $texto, int $limite = 15): array
    {
        $palabras = array_slice(array_filter(preg_split('/\s+/u', trim($texto)) ?: []), 0, 5);

        if ($palabras === []) {
            return [];
        }

        $consulta = DB::table('Estudiante as e')
            ->leftJoin('Historial_estudiante as h', 'h.ID_historial', '=', DB::raw(
                '(SELECT h2.ID_historial FROM Historial_estudiante h2 WHERE h2.ID_estudiante = e.ID_estudiante ORDER BY h2.Fecha_inicio DESC, h2.ID_historial DESC LIMIT 1)'
            ))
            ->select('e.ID_estudiante', 'e.Nombre', 'e.Apellido', 'e.Codigo_personal', 'e.Estado', 'h.Grado_seccion_texto', 'h.Nombre_jornada');

        foreach ($palabras as $palabra) {
            $like = '%'.addcslashes($palabra, '%_\\').'%';
            $consulta->where(fn ($q) => $q->where('e.Nombre', 'like', $like)
                ->orWhere('e.Apellido', 'like', $like)
                ->orWhere('e.Codigo_personal', 'like', $like));
        }

        return $consulta->orderBy('e.Estado')->orderBy('e.Apellido')->orderBy('e.Nombre')->limit($limite)->get()
            ->map(fn ($f) => [
                'id' => (int) $f->ID_estudiante,
                'nombre' => "{$f->Nombre} {$f->Apellido}",
                'codigo' => (string) $f->Codigo_personal,
                'seccion' => $f->Grado_seccion_texto ? $this->sinAnio($f->Grado_seccion_texto) : null,
                'jornada' => $f->Nombre_jornada,
                'activo' => (int) $f->Estado === 1,
            ])
            ->all();
    }

    /**
     * Datos del estudiante para los espacios, con la inscripción indicada
     * (la de la solicitud) o la más reciente. "previas" cuenta sus faltas
     * aprobadas del año por severidad, sin contar la solicitud indicada:
     * la reincidencia sugerida es previas + 1.
     *
     * @return array{id: int, valores: array<string, string>, previas: array<string, int>}|null
     */
    public function datosEstudiante(int $idEstudiante, ?int $idHistorial = null, ?int $anio = null, ?int $excluirSolicitud = null): ?array
    {
        $e = DB::table('Estudiante')->where('ID_estudiante', $idEstudiante)->first();

        if (! $e) {
            return null;
        }

        $h = DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->join('Nivel_academico as n', 'n.ID_nivel', '=', 'gs.ID_nivel')
            ->leftJoin('Carrera as c', 'c.ID_carrera', '=', 'gs.ID_carrera')
            ->where('h.ID_estudiante', $idEstudiante)
            ->when($idHistorial, fn ($q) => $q->where('h.ID_historial', $idHistorial))
            ->orderByDesc('h.Fecha_inicio')
            ->orderByDesc('h.ID_historial')
            ->select('h.ID_gradoseccion', 'h.Grado_seccion_texto', 'h.Nombre_jornada', 'gs.Anio', 'gs.Seccion', 'n.Nombre_nivel', 'c.Nombre_carrera')
            ->first();

        $anio ??= (int) now()->year;

        $docente = $h ? DB::table('v_asignacion_docente')
            ->where('ID_gradoseccion', $h->ID_gradoseccion)
            ->orderBy('ID_estado_actual')
            ->orderByDesc('Fecha_inicio')
            ->value('Docente') : null;

        $seccion = $h ? $this->sinAnio($h->Grado_seccion_texto) : '';

        return [
            'id' => (int) $e->ID_estudiante,
            'valores' => [
                'nombre' => "{$e->Nombre} {$e->Apellido}",
                'codigo' => (string) $e->Codigo_personal,
                'seccion' => $seccion,
                'grado' => trim(Str::before($seccion, ', Sección')),
                'nivel' => (string) ($h->Nombre_nivel ?? ''),
                'carrera' => (string) ($h->Nombre_carrera ?? ''),
                'jornada' => (string) ($h->Nombre_jornada ?? ''),
                'ciclo' => (string) ($h->Anio ?? $anio),
                'docente_guia' => (string) ($docente ?? ''),
            ],
            'previas' => $this->faltasAprobadas($idEstudiante, $anio, $excluirSolicitud),
        ];
    }

    /**
     * Todo lo que trae una solicitud: el estudiante con la sección que tenía
     * el día de la incidencia, la categoría, la descripción y quién la
     * reportó.
     *
     * @return array{id: int, estudiante: array, severidad: ?string, valores: array<string, string>}|null
     */
    public function datosSolicitud(int $idSolicitud): ?array
    {
        $s = DB::table('Solicitud_actitudinal as s')
            ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 's.ID_categoria')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 's.ID_periodo')
            ->where('s.ID_solicitud', $idSolicitud)
            ->select('s.*', 'c.Nombre_categoria', 'c.Nivel_severidad', 'p.Anio')
            ->first();

        if (! $s) {
            return null;
        }

        $estudiante = $this->datosEstudiante((int) $s->ID_estudiante, (int) $s->ID_historial, (int) $s->Anio, (int) $s->ID_solicitud);

        if (! $estudiante) {
            return null;
        }

        return [
            'id' => (int) $s->ID_solicitud,
            'estudiante' => $estudiante,
            'severidad' => in_array($s->Nivel_severidad, self::FALTAS, true) ? $s->Nivel_severidad : null,
            'valores' => [
                'fecha_incidencia' => $this->fechaLarga($s->Fecha_incidencia),
                'incidencia' => (string) $s->Nombre_categoria,
                'descripcion' => (string) $s->Descripcion,
                'solicitante' => $this->nombreUsuario((string) $s->Usuario_solicitante),
            ],
        ];
    }

    /** @return array<string, int> severidad => faltas aprobadas del año */
    public function faltasAprobadas(int $idEstudiante, int $anio, ?int $excluirSolicitud = null): array
    {
        $conteo = DB::table('Solicitud_actitudinal as s')
            ->join('Categoria_incidencia_actitudinal as c', 'c.ID_categoria', '=', 's.ID_categoria')
            ->join('Periodo_acad as p', 'p.ID_periodo', '=', 's.ID_periodo')
            ->where('s.ID_estudiante', $idEstudiante)
            ->where('s.Estado_solicitud', 2)
            ->where('p.Anio', $anio)
            ->whereIn('c.Nivel_severidad', self::FALTAS)
            ->when($excluirSolicitud, function ($q, $id) {
                // Solo las anteriores a la solicitud: abrirla después no cambia su número.
                $fecha = DB::table('Solicitud_actitudinal')->where('ID_solicitud', $id)->value('Fecha_incidencia');
                $q->where('s.ID_solicitud', '<>', $id)
                    ->where(fn ($q) => $q->where('s.Fecha_incidencia', '<', $fecha)
                        ->orWhere(fn ($q) => $q->where('s.Fecha_incidencia', $fecha)->where('s.ID_solicitud', '<', $id)));
            })
            ->groupBy('c.Nivel_severidad')
            ->selectRaw('c.Nivel_severidad AS sev, COUNT(*) AS n')
            ->pluck('n', 'sev');

        return collect(self::FALTAS)->mapWithKeys(fn ($sev) => [$sev => (int) ($conteo[$sev] ?? 0)])->all();
    }

    /** @return array<string, string> MENOR => Menor, … */
    public static function categorias(): array
    {
        return array_intersect_key(CategoriaIncidenciaResource::SEVERIDADES, array_flip(self::FALTAS));
    }

    public function fechaLarga(Carbon|string|null $fecha = null): string
    {
        return Carbon::parse($fecha ?? now())->locale('es')->translatedFormat('j \d\e F \d\e Y');
    }

    /** "1ro Básico, Sección A (2026)" → "1ro Básico, Sección A". */
    protected function sinAnio(string $texto): string
    {
        return trim(preg_replace('/\s*\(\d{4}\)\s*$/', '', $texto) ?? $texto);
    }

    /** Usuario_solicitante guarda el correo o nombre de quien la pidió. */
    protected function nombreUsuario(string $usuario): string
    {
        $nombre = DB::table('users')->where('email', $usuario)->orWhere('name', $usuario)->value('name');

        return (string) ($nombre ?? $usuario);
    }
}
