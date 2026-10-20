<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Carpeta de plantillas de incidencias
    |--------------------------------------------------------------------------
    |
    | Diseños de hoja (.docx de una sola página, con el encabezado y el pie
    | de página que se usan de fondo) en la raíz; el texto predeterminado
    | del documento en textos/ y los motivos precargados en motivos/, ambos
    | en Markdown. Control actitudinal > Plantillas de incidencias los carga
    | y elimina desde el navegador.
    |
    */

    'ruta' => env('PLANTILLAS_RUTA', base_path('designs')),

    /**
     * Archivos predeterminados: la opción por defecto de cada lista. No se
     * pueden eliminar desde la página; los que se carguen después, sí.
     * Rutas relativas a la carpeta.
     */
    'predeterminados' => [
        'Membrete institucional.docx',
        'textos/Reporte de incidencia.md',
        'motivos/Motivos generales.md',
    ],

    /** Tamaño máximo de un archivo cargado, en kilobytes. */
    'max_kb' => [
        'docx' => 10240,
        'md' => 512,
    ],

];
