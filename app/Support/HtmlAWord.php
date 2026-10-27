<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Convierte el HTML del editor de Plantillas de incidencias en el cuerpo
 * de un documento de Word (WordprocessingML). Entiende párrafos, títulos,
 * listas, tablas sencillas, negrita, cursiva, subrayado, tachado, fuente,
 * tamaño, color y alineación, que es lo que el editor produce; lo demás
 * se escribe como texto. El formato general (fuente, tamaño, interlineado,
 * espacio entre párrafos, alineación y sangría) llega en $formato.
 */
class HtmlAWord
{
    protected const BLOQUES = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'table', 'blockquote', 'hr', 'pre', 'section', 'article'];

    protected const ESCALA_TITULOS = ['h1' => 1.6, 'h2' => 1.35, 'h3' => 1.15, 'h4' => 1.0, 'h5' => 1.0, 'h6' => 1.0];

    /** Tamaños de <font size="1..7"> en puntos. */
    protected const TAMANOS_FONT = [1 => 8, 2 => 10, 3 => 12, 4 => 14, 5 => 18, 6 => 24, 7 => 36];

    protected string $fuente;

    protected float $tamano;

    protected float $interlineado;

    protected float $espacio;

    protected string $alineacion;

    protected float $sangria;

    /** Ancho útil de la hoja en twips, para repartir las columnas de las tablas. */
    protected int $ancho;

    /**
     * @param  array{fuente?: string, tamano?: float|int|string, interlineado?: float|int|string, espacio?: float|int|string, alineacion?: string, sangria?: float|int|string}  $formato
     */
    public function __construct(array $formato = [], int $anchoUtil = 9360)
    {
        $this->fuente = $this->limpiarFuente((string) ($formato['fuente'] ?? 'Arial')) ?: 'Arial';
        $this->tamano = $this->entre((float) ($formato['tamano'] ?? 12), 6, 72);
        $this->interlineado = $this->entre((float) ($formato['interlineado'] ?? 1.15), 0.8, 3);
        $this->espacio = $this->entre((float) ($formato['espacio'] ?? 8), 0, 48);
        $this->alineacion = in_array($formato['alineacion'] ?? null, ['left', 'center', 'right', 'justify'], true) ? $formato['alineacion'] : 'justify';
        $this->sangria = $this->entre((float) ($formato['sangria'] ?? 0), 0, 5);
        $this->ancho = max(2000, $anchoUtil);
    }

    /** XML de los párrafos y tablas, listo para ir dentro de <w:body>. */
    public function convertir(string $html): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previo = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><html><body><div id="raiz">'.$html.'</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previo);

        $raiz = $dom->getElementById('raiz');
        $xml = $raiz ? $this->bloques($raiz, ['alineacion' => $this->alineacion, 'izquierda' => 0]) : '';

        return $xml !== '' ? $xml : $this->parrafo([], []);
    }

    /**
     * Recorre los hijos: los elementos de bloque se convierten por separado y
     * el texto suelto entre ellos se junta en un párrafo.
     *
     * @param  array{alineacion: string, izquierda: int}  $ctx
     */
    protected function bloques(DOMNode $padre, array $ctx): string
    {
        $xml = '';
        $suelto = [];

        foreach (iterator_to_array($padre->childNodes) as $hijo) {
            if ($hijo instanceof DOMElement && in_array(strtolower($hijo->nodeName), self::BLOQUES, true)) {
                if ($this->hayContenido($suelto)) {
                    $xml .= $this->parrafoDe($suelto, $ctx, 'p');
                }
                $suelto = [];
                $xml .= $this->bloque($hijo, $ctx);
            } else {
                $suelto[] = $hijo;
            }
        }

        if ($this->hayContenido($suelto)) {
            $xml .= $this->parrafoDe($suelto, $ctx, 'p');
        }

        return $xml;
    }

    /** @param  array{alineacion: string, izquierda: int}  $ctx */
    protected function bloque(DOMElement $el, array $ctx): string
    {
        $nombre = strtolower($el->nodeName);
        $ctx['alineacion'] = $this->alineacionDe($el) ?? $ctx['alineacion'];

        switch ($nombre) {
            case 'ul':
            case 'ol':
                return $this->lista($el, $ctx, $nombre === 'ol');
            case 'table':
                return $this->tabla($el, $ctx);
            case 'hr':
                return '<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="auto"/></w:pBdr>'.$this->espaciado().'</w:pPr></w:p>';
            case 'blockquote':
                $ctx['izquierda'] += 720;

                return $this->bloques($el, $ctx);
            case 'div':
            case 'section':
            case 'article':
            case 'li':
                return $this->tieneBloques($el) ? $this->bloques($el, $ctx) : $this->parrafoDe(iterator_to_array($el->childNodes), $ctx, 'p');
            default:
                // p, h1…h6, pre. Un <p> no debería traer bloques, pero el navegador a veces los mete.
                return $this->tieneBloques($el) ? $this->bloques($el, $ctx) : $this->parrafoDe(iterator_to_array($el->childNodes), $ctx, $nombre);
        }
    }

    /** @param  array{alineacion: string, izquierda: int}  $ctx */
    protected function lista(DOMElement $lista, array $ctx, bool $numerada): string
    {
        $xml = '';
        $n = (int) ($lista->getAttribute('start') ?: 1);
        $sangria = $ctx['izquierda'] + 720;

        foreach (iterator_to_array($lista->childNodes) as $item) {
            if (! $item instanceof DOMElement) {
                continue;
            }

            if (in_array(strtolower($item->nodeName), ['ul', 'ol'], true)) {
                $xml .= $this->lista($item, ['alineacion' => $ctx['alineacion'], 'izquierda' => $sangria], strtolower($item->nodeName) === 'ol');

                continue;
            }

            $vineta = $numerada ? ($n++).'.' : '•';
            $propios = [];
            $sublistas = [];

            foreach (iterator_to_array($item->childNodes) as $hijo) {
                if ($hijo instanceof DOMElement && in_array(strtolower($hijo->nodeName), ['ul', 'ol'], true)) {
                    $sublistas[] = $hijo;
                } else {
                    $propios[] = $hijo;
                }
            }

            $runs = $this->run($vineta."\t", []).$this->recortar($this->runsDe($propios, []));
            $ppr = $this->pPr($this->alineacionDe($item) ?? ($ctx['alineacion'] === 'justify' ? 'justify' : 'left'), $sangria, -360, 0);
            $xml .= '<w:p>'.$ppr.$runs.'</w:p>';

            foreach ($sublistas as $sub) {
                $xml .= $this->lista($sub, ['alineacion' => $ctx['alineacion'], 'izquierda' => $sangria], strtolower($sub->nodeName) === 'ol');
            }
        }

        return $xml;
    }

    /** @param  array{alineacion: string, izquierda: int}  $ctx */
    protected function tabla(DOMElement $tabla, array $ctx): string
    {
        $filas = [];

        foreach ($this->descendientes($tabla, 'tr') as $tr) {
            $celdas = array_values(array_filter(iterator_to_array($tr->childNodes),
                fn ($n) => $n instanceof DOMElement && in_array(strtolower($n->nodeName), ['td', 'th'], true)));
            if ($celdas !== []) {
                $filas[] = $celdas;
            }
        }

        if ($filas === []) {
            return '';
        }

        $columnas = max(array_map('count', $filas));
        $anchoCol = intdiv($this->ancho - $ctx['izquierda'], $columnas);
        $bordes = $tabla->hasAttribute('border') && $tabla->getAttribute('border') !== '0';
        $valBorde = $bordes ? 'single' : 'nil';

        $xml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/>'
            .($ctx['izquierda'] ? '<w:tblInd w:w="'.$ctx['izquierda'].'" w:type="dxa"/>' : '')
            .'<w:tblBorders>'.implode('', array_map(fn ($lado) => "<w:{$lado} w:val=\"{$valBorde}\" w:sz=\"4\" w:space=\"0\" w:color=\"auto\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])).'</w:tblBorders>'
            .'<w:tblLayout w:type="fixed"/><w:tblLook w:val="0000"/></w:tblPr><w:tblGrid>'
            .str_repeat('<w:gridCol w:w="'.$anchoCol.'"/>', $columnas).'</w:tblGrid>';

        foreach ($filas as $celdas) {
            $xml .= '<w:tr>';
            foreach ($celdas as $i => $celda) {
                $negrita = strtolower($celda->nodeName) === 'th' && ! $this->esFilaDeLineas($celdas);
                $cctx = ['alineacion' => $this->alineacionDe($celda) ?? ($negrita ? 'center' : 'left'), 'izquierda' => 0];
                $contenido = $this->tieneBloques($celda)
                    ? $this->bloques($celda, $cctx)
                    : $this->parrafoDe(iterator_to_array($celda->childNodes), $cctx, 'td', $negrita ? ['b' => true] : []);
                $span = $i === count($celdas) - 1 ? $columnas - count($celdas) + 1 : 1;
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.($anchoCol * $span).'" w:type="dxa"/>'.($span > 1 ? '<w:gridSpan w:val="'.$span.'"/>' : '').'</w:tcPr>'
                    .($contenido !== '' ? $contenido : '<w:p/>').'</w:tc>';
            }
            $xml .= '</w:tr>';
        }

        // Word une dos tablas seguidas; un párrafo vacío las separa.
        return $xml.'</w:tbl><w:p><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr></w:p>';
    }

    /**
     * Encabezados de firma ("______") de las tablas Markdown: van sin negrita.
     *
     * @param  list<DOMElement>  $celdas
     */
    protected function esFilaDeLineas(array $celdas): bool
    {
        foreach ($celdas as $celda) {
            if (! preg_match('/^[\s_\x{00A0}]*$/u', $celda->textContent)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<DOMNode>  $nodos
     * @param  array{alineacion: string, izquierda: int}  $ctx
     * @param  array<string, mixed>  $estilo
     */
    protected function parrafoDe(array $nodos, array $ctx, string $etiqueta, array $estilo = []): string
    {
        $esTitulo = isset(self::ESCALA_TITULOS[$etiqueta]);

        if ($esTitulo) {
            $estilo['b'] = true;
            $estilo['tamano'] = round($this->tamano * self::ESCALA_TITULOS[$etiqueta] * 2) / 2;
        }

        if ($etiqueta === 'pre') {
            $estilo['fuente'] = 'Courier New';
        }

        $primera = ($etiqueta === 'p' && in_array($ctx['alineacion'], ['left', 'justify'], true)) ? (int) round($this->sangria * 567) : 0;

        return '<w:p>'.$this->pPr($ctx['alineacion'], $ctx['izquierda'], $primera, $esTitulo ? 1 : 0)
            .$this->recortar($this->runsDe($nodos, $estilo)).'</w:p>';
    }

    /**
     * Como el navegador, sin espacios al inicio del párrafo ni al inicio de
     * la línea que sigue a un salto (el salto de línea del HTML después de
     * un <br> se vuelve un espacio).
     */
    protected function recortar(string $runs): string
    {
        $texto = '(<w:r><w:rPr>(?:(?!<\/w:rPr>).)*<\/w:rPr><w:t xml:space="preserve">) +';
        $runs = preg_replace('/^'.$texto.'/s', '$1', $runs, 1) ?? $runs;

        $runs = preg_replace('/(<w:br\/><\/w:r>)'.$texto.'/s', '$1$2', $runs) ?? $runs;

        return preg_replace('/<w:r><w:rPr>(?:(?!<\/w:rPr>).)*<\/w:rPr><w:t xml:space="preserve"><\/w:t><\/w:r>/s', '', $runs) ?? $runs;
    }

    /** @param  array<string, mixed>  $estilo */
    protected function parrafo(array $nodos, array $estilo): string
    {
        return '<w:p>'.$this->pPr($this->alineacion, 0, 0, 0).$this->runsDe($nodos, $estilo).'</w:p>';
    }

    protected function pPr(string $alineacion, int $izquierda, int $primera, int $conservarCon): string
    {
        $jc = ['left' => 'left', 'center' => 'center', 'right' => 'right', 'justify' => 'both'][$alineacion] ?? 'left';
        $ind = '';

        if ($izquierda || $primera) {
            $ind = '<w:ind w:left="'.$izquierda.'"'.($primera > 0 ? ' w:firstLine="'.$primera.'"' : '').($primera < 0 ? ' w:hanging="'.(-$primera).'"' : '').'/>';
        }

        return '<w:pPr>'.($conservarCon ? '<w:keepNext/>' : '').$this->espaciado().$ind.'<w:jc w:val="'.$jc.'"/></w:pPr>';
    }

    protected function espaciado(): string
    {
        return '<w:spacing w:before="0" w:after="'.(int) round($this->espacio * 20).'" w:line="'.(int) round($this->interlineado * 240).'" w:lineRule="auto"/>';
    }

    /**
     * @param  list<DOMNode>  $nodos
     * @param  array<string, mixed>  $estilo
     */
    protected function runsDe(array $nodos, array $estilo): string
    {
        $xml = '';

        foreach ($nodos as $nodo) {
            $xml .= $this->inline($nodo, $estilo);
        }

        return $xml;
    }

    /** @param  array<string, mixed>  $estilo */
    protected function inline(DOMNode $nodo, array $estilo): string
    {
        if ($nodo instanceof DOMText) {
            $texto = preg_replace('/[ \t\r\n]+/u', ' ', $nodo->wholeText) ?? '';

            return $texto === '' ? '' : $this->run($texto, $estilo);
        }

        if (! $nodo instanceof DOMElement) {
            return '';
        }

        $nombre = strtolower($nodo->nodeName);

        if ($nombre === 'br') {
            return '<w:r><w:br/></w:r>';
        }

        if (in_array($nombre, ['script', 'style', 'img', 'svg', 'button', 'input'], true)) {
            return '';
        }

        if (in_array($nombre, self::BLOQUES, true)) {
            // Un bloque dentro de texto (p. ej. un <div> en una celda): salto de línea y su texto.
            return '<w:r><w:br/></w:r>'.$this->runsDe(iterator_to_array($nodo->childNodes), $estilo);
        }

        $estilo = $this->estiloDe($nodo, $estilo);

        return $this->runsDe(iterator_to_array($nodo->childNodes), $estilo);
    }

    /**
     * @param  array<string, mixed>  $estilo
     * @return array<string, mixed>
     */
    protected function estiloDe(DOMElement $el, array $estilo): array
    {
        $nombre = strtolower($el->nodeName);

        match ($nombre) {
            'b', 'strong' => $estilo['b'] = true,
            'i', 'em' => $estilo['i'] = true,
            'u', 'ins' => $estilo['u'] = true,
            's', 'strike', 'del' => $estilo['s'] = true,
            'sup' => $estilo['vert'] = 'superscript',
            'sub' => $estilo['vert'] = 'subscript',
            'code' => $estilo['fuente'] = 'Courier New',
            default => null,
        };

        if ($nombre === 'font') {
            if ($el->getAttribute('face')) {
                $estilo['fuente'] = $this->limpiarFuente($el->getAttribute('face'));
            }
            if (isset(self::TAMANOS_FONT[(int) $el->getAttribute('size')])) {
                $estilo['tamano'] = self::TAMANOS_FONT[(int) $el->getAttribute('size')];
            }
            if ($color = $this->color($el->getAttribute('color'))) {
                $estilo['color'] = $color;
            }
        }

        foreach ($this->css($el) as $propiedad => $original) {
            $valor = strtolower($original);
            switch ($propiedad) {
                case 'font-weight':
                    $estilo['b'] = in_array($valor, ['bold', 'bolder'], true) || (int) $valor >= 600;
                    break;
                case 'font-style':
                    $estilo['i'] = $valor === 'italic' || $valor === 'oblique';
                    break;
                case 'text-decoration':
                case 'text-decoration-line':
                    if (str_contains($valor, 'underline')) {
                        $estilo['u'] = true;
                    }
                    if (str_contains($valor, 'line-through')) {
                        $estilo['s'] = true;
                    }
                    break;
                case 'font-family':
                    if ($fuente = $this->limpiarFuente($original)) {
                        $estilo['fuente'] = $fuente;
                    }
                    break;
                case 'font-size':
                    if ($pt = $this->puntos($valor, (float) ($estilo['tamano'] ?? $this->tamano))) {
                        $estilo['tamano'] = $pt;
                    }
                    break;
                case 'color':
                    if ($color = $this->color($valor)) {
                        $estilo['color'] = $color;
                    }
                    break;
            }
        }

        return $estilo;
    }

    /** @param  array<string, mixed>  $estilo */
    protected function run(string $texto, array $estilo): string
    {
        $fuente = htmlspecialchars((string) ($estilo['fuente'] ?? $this->fuente), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $medios = (int) round(((float) ($estilo['tamano'] ?? $this->tamano)) * 2);

        $rpr = '<w:rPr><w:rFonts w:ascii="'.$fuente.'" w:hAnsi="'.$fuente.'" w:cs="'.$fuente.'" w:eastAsia="'.$fuente.'"/>'
            .(! empty($estilo['b']) ? '<w:b/><w:bCs/>' : '')
            .(! empty($estilo['i']) ? '<w:i/><w:iCs/>' : '')
            .(! empty($estilo['s']) ? '<w:strike/>' : '')
            .(! empty($estilo['color']) ? '<w:color w:val="'.$estilo['color'].'"/>' : '')
            .'<w:sz w:val="'.$medios.'"/><w:szCs w:val="'.$medios.'"/>'
            .(! empty($estilo['u']) ? '<w:u w:val="single"/>' : '')
            .(! empty($estilo['vert']) ? '<w:vertAlign w:val="'.$estilo['vert'].'"/>' : '')
            .'</w:rPr>';

        $xml = '';
        foreach (explode("\t", $texto) as $i => $parte) {
            if ($i > 0) {
                $xml .= '<w:tab/>';
            }
            if ($parte !== '') {
                $xml .= '<w:t xml:space="preserve">'.htmlspecialchars($this->sinControl($parte), ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t>';
            }
        }

        return '<w:r>'.$rpr.$xml.'</w:r>';
    }

    /** @param  list<DOMNode>  $nodos */
    protected function hayContenido(array $nodos): bool
    {
        foreach ($nodos as $nodo) {
            if ($nodo instanceof DOMElement || trim($nodo->textContent ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    protected function tieneBloques(DOMElement $el): bool
    {
        foreach ($el->childNodes as $hijo) {
            if ($hijo instanceof DOMElement && in_array(strtolower($hijo->nodeName), self::BLOQUES, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<DOMElement> */
    protected function descendientes(DOMElement $el, string $etiqueta): array
    {
        $lista = [];
        foreach ($el->getElementsByTagName($etiqueta) as $n) {
            $lista[] = $n;
        }

        return $lista;
    }

    protected function alineacionDe(DOMElement $el): ?string
    {
        $valor = strtolower($this->css($el)['text-align'] ?? $el->getAttribute('align'));

        return match ($valor) {
            'left', 'start' => 'left',
            'center' => 'center',
            'right', 'end' => 'right',
            'justify' => 'justify',
            default => null,
        };
    }

    /** @return array<string, string> */
    protected function css(DOMElement $el): array
    {
        $css = [];

        foreach (explode(';', $el->getAttribute('style')) as $declaracion) {
            [$propiedad, $valor] = array_pad(explode(':', $declaracion, 2), 2, '');
            if (trim($propiedad) !== '') {
                $css[strtolower(trim($propiedad))] = trim(str_replace('!important', '', $valor));
            }
        }

        return $css;
    }

    protected function puntos(string $valor, float $base): ?float
    {
        if (! preg_match('/^([\d.]+)\s*(pt|px|em|rem|%)?$/', trim($valor), $m)) {
            return match (trim($valor)) {
                'x-small' => 7.5, 'small' => 10, 'medium' => 12, 'large' => 13.5, 'x-large' => 18, 'xx-large' => 24,
                default => null,
            };
        }

        $n = (float) $m[1];
        $pt = match ($m[2] ?? 'px') {
            'pt' => $n,
            'em', 'rem' => $n * $base,
            '%' => $n * $base / 100,
            default => $n * 0.75,
        };

        return $this->entre($pt, 4, 96);
    }

    protected function color(string $valor): ?string
    {
        $valor = trim(strtolower($valor));

        if (preg_match('/^#([0-9a-f]{6})$/', $valor, $m)) {
            return strtoupper($m[1]);
        }
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $valor, $m)) {
            return strtoupper($m[1].$m[1].$m[2].$m[2].$m[3].$m[3]);
        }
        if (preg_match('/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/', $valor, $m)) {
            return sprintf('%02X%02X%02X', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }

        return null;
    }

    /** Primera familia de una lista CSS, sin comillas ni caracteres raros. */
    protected function limpiarFuente(string $valor): string
    {
        $primera = trim(explode(',', $valor)[0], " \t\"'");

        return mb_substr(preg_replace('/[^\pL\pN \-]/u', '', $primera) ?? '', 0, 40);
    }

    protected function sinControl(string $texto): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $texto) ?? '';
    }

    protected function entre(float $n, float $min, float $max): float
    {
        return max($min, min($max, $n));
    }
}
