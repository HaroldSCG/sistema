<?php

namespace App\Services;

use App\Support\HtmlAWord;
use RuntimeException;
use ZipArchive;

/**
 * Arma el .docx de Plantillas de incidencias: copia el diseño de hoja
 * (o una hoja carta en blanco si no hay diseño) y cambia su cuerpo por el
 * texto del editor. Se conservan el tamaño y los márgenes de la hoja, el
 * encabezado, el pie de página y el fondo del diseño.
 */
class DocumentoWordService
{
    /**
     * @param  array<string, mixed>  $formato
     * @param  array{ancho: int, alto: int}|null  $hoja  Tamaño en twips; null deja el del diseño.
     * @return string Ruta de un archivo temporal; quien llama lo borra.
     */
    public function generar(string $html, array $formato, ?string $rutaDiseno, ?array $hoja = null): string
    {
        $destino = tempnam(sys_get_temp_dir(), 'incidencia').'.docx';

        if ($rutaDiseno) {
            if (! @copy($rutaDiseno, $destino)) {
                throw new RuntimeException('No se pudo leer el diseño de hoja.');
            }
        } else {
            $this->hojaEnBlanco($destino);
        }

        $zip = new ZipArchive;
        if ($zip->open($destino) !== true) {
            throw new RuntimeException('El diseño de hoja está dañado.');
        }

        $documento = (string) $zip->getFromName('word/document.xml');
        $seccion = $this->seccion($documento);

        if ($hoja) {
            $seccion = $this->conHoja($seccion, $hoja['ancho'], $hoja['alto']);
        }
        $cuerpo = (new HtmlAWord($formato, $this->anchoUtil($seccion)))->convertir($html);

        if (! preg_match('/<w:body\b[^>]*>/', $documento, $m, PREG_OFFSET_CAPTURE)) {
            $zip->close();
            throw new RuntimeException('El diseño de hoja no tiene cuerpo de documento.');
        }

        $inicio = $m[0][1] + strlen($m[0][0]);
        $fin = strrpos($documento, '</w:body>');
        $documento = substr($documento, 0, $inicio).$cuerpo.$seccion.substr($documento, $fin);

        $zip->addFromString('word/document.xml', $documento);

        if (($configuracion = $zip->getFromName('word/settings.xml')) !== false) {
            $zip->addFromString('word/settings.xml', $this->sinEstirarSaltos($configuracion));
        }

        $zip->close();

        return $destino;
    }

    /** El último <w:sectPr> del cuerpo: hoja, márgenes y referencias al encabezado y pie. */
    protected function seccion(string $documento): string
    {
        $fin = strrpos($documento, '</w:body>');
        $inicio = $fin === false ? false : strrpos(substr($documento, 0, $fin), '<w:sectPr');

        if ($inicio === false) {
            return $this->seccionCarta();
        }

        $trozo = substr($documento, $inicio, $fin - $inicio);

        // Debe ser el sectPr del cuerpo y no uno dentro de un párrafo.
        if (preg_match('/^<w:sectPr\b[^>]*\/>|^<w:sectPr\b.*<\/w:sectPr>/s', $trozo, $m) && ! str_contains(substr($trozo, strlen($m[0])), '<w:p')) {
            return $m[0];
        }

        return $this->seccionCarta();
    }

    /**
     * En un párrafo justificado, Word estira la línea que termina en un
     * salto de línea (Mayús+Enter); el navegador no. Esta opción de
     * compatibilidad hace que Word tampoco lo haga y el documento se vea
     * como la vista previa.
     */
    protected function sinEstirarSaltos(string $configuracion): string
    {
        if (str_contains($configuracion, '<w:doNotExpandShiftReturn')) {
            return $configuracion;
        }

        if (preg_match('/<w:compat\s*>/', $configuracion, $m, PREG_OFFSET_CAPTURE)) {
            $fin = $m[0][1] + strlen($m[0][0]);

            return substr($configuracion, 0, $fin).'<w:doNotExpandShiftReturn/>'.substr($configuracion, $fin);
        }

        if (preg_match('/<w:compat\s*\/>/', $configuracion)) {
            return preg_replace('/<w:compat\s*\/>/', '<w:compat><w:doNotExpandShiftReturn/></w:compat>', $configuracion, 1);
        }

        // <w:compat> va antes de estos elementos en el esquema de settings.xml.
        $siguientes = '(?:<w:docVars\b|<w:rsids\b|<m:mathPr\b|<w:attachedSchema\b|<w:themeFontLang\b|<w:clrSchemeMapping\b|<w:doNotIncludeSubdocsInStats\b'
            .'|<w:doNotAutoCompressPictures\b|<w:forceUpgrade\b|<w:captions\b|<w:readModeInkLockDown\b|<w:smartTagType\b|<sl:schemaLibrary\b'
            .'|<w:shapeDefaults\b|<w:doNotEmbedSmartTags\b|<w:decimalSymbol\b|<w:listSeparator\b|<\/w:settings>)';

        return preg_replace('/'.$siguientes.'/', '<w:compat><w:doNotExpandShiftReturn/></w:compat>$0', $configuracion, 1) ?? $configuracion;
    }

    /** Cambia el tamaño de la hoja (vertical) y conserva márgenes, encabezado y pie. */
    protected function conHoja(string $seccion, int $ancho, int $alto): string
    {
        $pgSz = '<w:pgSz w:w="'.$ancho.'" w:h="'.$alto.'"/>';

        if (preg_match('/<w:pgSz\b[^>]*\/>/', $seccion)) {
            return preg_replace('/<w:pgSz\b[^>]*\/>/', $pgSz, $seccion, 1);
        }

        // Sin <w:pgSz>: va después de las referencias al encabezado y pie, como pide el esquema.
        if (preg_match('/^(<w:sectPr\b[^>]*>(?:\s*<w:(?:headerReference|footerReference|footnotePr|endnotePr|type)\b[^>]*\/>)*)/', $seccion, $m)) {
            return $m[1].$pgSz.substr($seccion, strlen($m[1]));
        }

        return preg_replace('/^<w:sectPr\b[^>]*\/>$/', '<w:sectPr>'.$pgSz.'</w:sectPr>', $seccion) ?? $seccion;
    }

    /** Ancho de la hoja menos los márgenes, en twips. */
    protected function anchoUtil(string $seccion): int
    {
        $ancho = preg_match('/<w:pgSz\b[^>]*w:w="(\d+)"/', $seccion, $m) ? (int) $m[1] : 12240;
        $izq = preg_match('/<w:pgMar\b[^>]*w:left="(-?\d+)"/', $seccion, $m) ? (int) $m[1] : 1440;
        $der = preg_match('/<w:pgMar\b[^>]*w:right="(-?\d+)"/', $seccion, $m) ? (int) $m[1] : 1440;

        return $ancho - max(0, $izq) - max(0, $der);
    }

    protected function seccionCarta(): string
    {
        return '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr>';
    }

    /** Documento mínimo de una hoja carta, para cuando no hay diseños. */
    protected function hojaEnBlanco(string $ruta): void
    {
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el documento.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .$this->seccionCarta().'</w:body></w:document>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
            .'</Relationships>');
        $zip->addFromString('word/settings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:compat/></w:settings>');
        $zip->close();
    }
}
