<?php

namespace Tests\Feature;

use App\Services\DocumentoWordService;
use App\Services\PlantillasService;
use App\Support\HtmlAWord;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** Plantillas de incidencias: archivos de designs/, validación del Word y exportación. */
class PlantillasIncidenciaTest extends TestCase
{
    protected string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->carpeta = sys_get_temp_dir().'/plantillas-'.uniqid();
        File::ensureDirectoryExists($this->carpeta);
        config(['plantillas.ruta' => $this->carpeta]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);

        parent::tearDown();
    }

    public function test_los_archivos_de_ejemplo_de_designs_son_validos(): void
    {
        config(['plantillas.ruta' => base_path('designs')]);
        $plantillas = app(PlantillasService::class);

        $this->assertNotEmpty($plantillas->disenos());
        foreach ($plantillas->disenos() as $diseno) {
            $this->assertNull($plantillas->errorDocx($plantillas->rutaDiseno($diseno['archivo'])), $diseno['archivo']);
        }

        $this->assertNotEmpty($plantillas->textos());
        $this->assertStringContainsString('[Nombre del Estudiante]', $plantillas->textos()[0]['html']);
        $this->assertStringContainsString('[Motivo]', $plantillas->textos()[0]['html']);

        $motivos = $plantillas->motivos()[0]['motivos'];
        $this->assertGreaterThanOrEqual(5, count($motivos));
        $this->assertSame('Uso del teléfono celular en clase', $motivos[0]['titulo']);
    }

    public function test_separa_los_motivos_por_titulo_e_ignora_lo_anterior(): void
    {
        $motivos = app(PlantillasService::class)->separarMotivos("Nota previa\n\n# Primero\nTexto **uno**.\n\n# Segundo #\nTexto dos.\n```\n# no es título\n```\n");

        $this->assertCount(2, $motivos);
        $this->assertSame('Primero', $motivos[0]['titulo']);
        $this->assertSame('<p>Texto <strong>uno</strong>.</p>', $motivos[0]['html']);
        $this->assertSame('Segundo', $motivos[1]['titulo']);
        $this->assertStringContainsString('# no es título', $motivos[1]['html']);
    }

    public function test_el_markdown_no_deja_pasar_html(): void
    {
        $html = app(PlantillasService::class)->html('Hola <script>alert(1)</script> [x](javascript:alert(1))');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function test_acepta_un_word_de_una_hoja_y_lo_guarda_sin_pisar_otro(): void
    {
        $plantillas = app(PlantillasService::class);
        $ruta = $this->docx('<w:p><w:r><w:t>Hola</w:t></w:r></w:p>', 1);

        $this->assertSame('Mi diseño.docx', $plantillas->guardarDiseno(new UploadedFile($ruta, 'Mi diseño.docx', null, null, true)));
        $this->assertSame('Mi diseño (2).docx', $plantillas->guardarDiseno(new UploadedFile($ruta, 'Mi diseño.docx', null, null, true)));
        $this->assertCount(2, $plantillas->disenos());

        $plantillas->eliminarDiseno('Mi diseño.docx');
        $this->assertSame(['Mi diseño (2).docx'], array_column($plantillas->disenos(), 'archivo'));
    }

    public function test_rechaza_un_word_de_varias_hojas(): void
    {
        $plantillas = app(PlantillasService::class);

        $porMetadatos = $this->docx('<w:p/>', 3);
        $this->assertStringContainsString('3 hojas', $plantillas->errorDocx($porMetadatos));

        $porSalto = $this->docx('<w:p><w:r><w:br w:type="page"/></w:r></w:p>', null);
        $this->assertStringContainsString('más de una hoja', $plantillas->errorDocx($porSalto));

        $porSeccion = $this->docx('<w:p><w:pPr><w:sectPr/></w:pPr></w:p>', null);
        $this->assertStringContainsString('más de una hoja', $plantillas->errorDocx($porSeccion));

        $this->expectException(RuntimeException::class);
        $plantillas->guardarDiseno(new UploadedFile($porSalto, 'dos.docx', null, null, true));
    }

    public function test_rechaza_archivos_que_no_son_word(): void
    {
        $falso = tempnam(sys_get_temp_dir(), 'falso');
        file_put_contents($falso, 'no soy un zip');

        $this->assertStringContainsString('no es un documento de Word', app(PlantillasService::class)->errorDocx($falso));
    }

    public function test_no_elimina_fuera_de_la_carpeta(): void
    {
        $this->expectException(RuntimeException::class);

        app(PlantillasService::class)->eliminarMarkdown('textos', '../../.env');
    }

    public function test_los_archivos_predeterminados_no_se_eliminan_y_los_demas_si(): void
    {
        $plantillas = app(PlantillasService::class);
        File::ensureDirectoryExists($this->carpeta.'/textos');
        file_put_contents($this->carpeta.'/textos/Reporte de incidencia.md', "# Base\n");
        file_put_contents($this->carpeta.'/textos/Otro.md', "# Otro\n");

        $this->assertSame([true, false], array_column($plantillas->textos(), 'predeterminado'));
        $this->assertNotNull($plantillas->rutaMarkdown('textos', 'Reporte de incidencia.md'));
        $this->assertNull($plantillas->rutaMarkdown('textos', '../.env'));

        $plantillas->eliminarMarkdown('textos', 'Otro.md');
        $this->assertFileDoesNotExist($this->carpeta.'/textos/Otro.md');

        $this->expectExceptionMessage('no se puede eliminar');
        $plantillas->eliminarMarkdown('textos', 'Reporte de incidencia.md');
    }

    public function test_el_diseno_predeterminado_no_se_elimina(): void
    {
        copy(base_path('designs/Membrete institucional.docx'), $this->carpeta.'/Membrete institucional.docx');

        $this->assertTrue(app(PlantillasService::class)->disenos()[0]['predeterminado']);
        $this->expectExceptionMessage('no se puede eliminar');
        app(PlantillasService::class)->eliminarDiseno('Membrete institucional.docx');
    }

    public function test_los_motivos_sin_titulos_no_se_cargan(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'md');
        file_put_contents($ruta, "Solo texto sin títulos.\n");

        $this->expectExceptionMessage('No se encontró ningún motivo');
        app(PlantillasService::class)->guardarMarkdown('motivos', new UploadedFile($ruta, 'motivos.md', null, null, true));
    }

    public function test_convierte_el_html_del_editor_a_word(): void
    {
        $xml = (new HtmlAWord(['fuente' => 'Times New Roman', 'tamano' => 11, 'interlineado' => 1.5, 'espacio' => 6, 'alineacion' => 'justify']))
            ->convertir('<h1>Título</h1><p style="text-align: center">Hola <b>Ana</b> <i>y</i> <u>Luis</u> &amp; <span style="font-family: Georgia">otros</span></p>'
                .'<ul><li>uno</li><li>dos</li></ul><table><tr><th>____</th><th>____</th></tr><tr><td>Firma</td><td>Firma</td></tr></table>');

        $this->assertStringContainsString('w:ascii="Times New Roman"', $xml);
        $this->assertStringContainsString('<w:sz w:val="22"/>', $xml);
        $this->assertStringContainsString('<w:sz w:val="35"/>', $xml); // título: 11 × 1.6
        $this->assertStringContainsString('w:line="360"', $xml);
        $this->assertStringContainsString('w:after="120"', $xml);
        $this->assertStringContainsString('<w:jc w:val="center"/>', $xml);
        $this->assertStringContainsString('<w:b/><w:bCs/>', $xml);
        $this->assertStringContainsString('<w:i/><w:iCs/>', $xml);
        $this->assertStringContainsString('<w:u w:val="single"/>', $xml);
        $this->assertStringContainsString('w:ascii="Georgia"', $xml);
        $this->assertStringContainsString('&amp;', $xml);
        $this->assertStringContainsString('•', $xml);
        $this->assertStringContainsString('<w:tbl>', $xml);
        $this->assertSame(2, substr_count($xml, '<w:gridCol '));

        $dom = new \DOMDocument;
        $this->assertTrue($dom->loadXML('<w:body xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$xml.'</w:body>'));
    }

    public function test_no_deja_espacios_al_inicio_de_la_linea_despues_de_un_salto(): void
    {
        $xml = (new HtmlAWord)->convertir("<p> <strong>Estudiante:</strong> Ana<br />\n<strong>Código:</strong> E-1</p>");

        $this->assertStringContainsString('<w:t xml:space="preserve">Estudiante:</w:t>', $xml);
        $this->assertStringContainsString('<w:t xml:space="preserve">Código:</w:t>', $xml);
        $this->assertStringNotContainsString('<w:t xml:space="preserve"></w:t>', $xml);
    }

    public function test_el_word_exportado_conserva_el_encabezado_del_diseno(): void
    {
        $diseno = base_path('designs/Membrete institucional.docx');
        $ruta = app(DocumentoWordService::class)->generar('<p>Hola <strong>mundo</strong></p>', [], $diseno);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($ruta) === true);
        $documento = $zip->getFromName('word/document.xml');
        $this->assertNotFalse($zip->getFromName('word/header1.xml'));
        $zip->close();
        unlink($ruta);

        $this->assertStringContainsString('Hola ', $documento);
        $this->assertStringContainsString('<w:headerReference', $documento);
        $this->assertSame(1, substr_count($documento, '<w:sectPr'));
        $this->assertTrue((new \DOMDocument)->loadXML($documento));
    }

    public function test_el_word_exportado_usa_el_tamano_de_hoja_elegido(): void
    {
        $ruta = app(DocumentoWordService::class)->generar('<p>Hola</p>', [], base_path('designs/Membrete institucional.docx'), ['ancho' => 12240, 'alto' => 18720]);

        $zip = new ZipArchive;
        $zip->open($ruta);
        $documento = $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($ruta);

        $this->assertStringContainsString('<w:pgSz w:w="12240" w:h="18720"/>', $documento);
        $this->assertStringContainsString('<w:headerReference', $documento);
    }

    public function test_las_preferencias_se_guardan_limpias_por_usuario(): void
    {
        Storage::fake('local');
        $plantillas = app(PlantillasService::class);

        $this->assertNull($plantillas->preferencias(7));

        $guardadas = $plantillas->guardarPreferencias(7, [
            'formato' => ['fuente' => 'Georgia', 'tamano' => '11', 'interlineado' => 1.5, 'espacio' => 99, 'alineacion' => 'left', 'sangria' => 1.25],
            'hoja' => 'oficio',
            'firmas' => ['encargado', 'inventada', 'estudiante'],
        ]);

        $this->assertSame('Georgia', $guardadas['formato']['fuente']);
        $this->assertSame(11.0, $guardadas['formato']['tamano']);
        $this->assertSame(8.0, $guardadas['formato']['espacio']); // fuera de las opciones: vuelve al inicial
        $this->assertSame('oficio', $guardadas['hoja']);
        $this->assertSame(['estudiante', 'encargado'], $guardadas['firmas']);
        $this->assertEquals($guardadas, $plantillas->preferencias(7));
        $this->assertNull($plantillas->preferencias(8));
    }

    public function test_sin_diseno_exporta_una_hoja_en_blanco(): void
    {
        $ruta = app(DocumentoWordService::class)->generar('Texto suelto', [], null);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($ruta) === true);
        $documento = $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($ruta);

        $this->assertStringContainsString('Texto suelto', $documento);
        $this->assertStringContainsString('<w:pgSz w:w="12240"', $documento);
    }

    /** Un .docx mínimo con el cuerpo dado y, si se indica, el número de páginas en app.xml. */
    protected function docx(string $cuerpo, ?int $paginas): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($ruta, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .$cuerpo.'<w:sectPr><w:pgSz w:w="12240" w:h="15840"/></w:sectPr></w:body></w:document>');
        if ($paginas !== null) {
            $zip->addFromString('docProps/app.xml', "<Properties><Pages>{$paginas}</Pages></Properties>");
        }
        $zip->close();

        return $ruta;
    }
}
