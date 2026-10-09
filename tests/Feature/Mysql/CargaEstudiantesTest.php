<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Filament\Pages\CargaEstudiantes;
use App\Filament\Resources\EstudianteResource\Pages\ListEstudiantes;
use App\Models\Estudiante;
use App\Models\User;
use App\Services\CargaEstudiantesService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * Carga de estudiantes desde Excel contra MySQL real: la plantilla, la
 * lectura (solo columnas A a C), el estado de carga de cada fila, la
 * edición en la tabla y la creación, que deja en la tabla solo las filas
 * con error.
 */
class CargaEstudiantesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL: active MYSQL_PRUEBAS=1 con una base recién cargada.');
        }

        $this->como('secretaria-carga@colegio.local', [Rol::Secretaria]);
    }

    protected function como(string $email, array $roles): User
    {
        $usuario = User::query()->firstOrCreate(['email' => $email], ['name' => $email, 'password' => 'secreto123']);
        $usuario->syncRoles(array_map(fn (Rol $r) => $r->value, $roles));
        $this->flushSession();
        $this->actingAs($usuario);

        return $usuario;
    }

    /** @param  list<list<mixed>>  $filas */
    protected function excel(array $filas): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'carga').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($ruta);
        foreach ($filas as $fila) {
            $writer->addRow(Row::fromValues($fila));
        }
        $writer->close();

        return UploadedFile::fake()->createWithContent('alumnos.xlsx', file_get_contents($ruta));
    }

    /** @return array<string, array{codigo: ?string, nombre: ?string, apellido: ?string, estado: string}> codigo => fila */
    protected function filas($pagina): array
    {
        return collect($pagina->get('filas'))->keyBy('codigo')->all();
    }

    public function test_01_la_plantilla_trae_los_encabezados_y_no_trae_estudiantes(): void
    {
        $respuesta = app(CargaEstudiantesService::class)->plantilla();
        $ruta = $respuesta->getFile()->getPathname();

        $reader = new Reader;
        $reader->open($ruta);
        foreach ($reader->getSheetIterator() as $hoja) {
            $this->assertSame('Estudiantes', $hoja->getName());
            foreach ($hoja->getRowIterator() as $row) {
                $this->assertSame(CargaEstudiantesService::ENCABEZADOS, $row->toArray());
                break;
            }
        }
        $reader->close();

        $this->assertSame([], app(CargaEstudiantesService::class)->leer($ruta));

        Livewire::test(CargaEstudiantes::class)
            ->assertOk()
            ->assertSee('Descargar plantilla');
    }

    public function test_02_lee_el_excel_revisa_cada_fila_y_crea_solo_las_correctas(): void
    {
        Estudiante::query()->firstOrCreate(['Codigo_personal' => 'C-900'], ['Nombre' => 'Ya', 'Apellido' => 'Existía']);

        $pagina = Livewire::test(CargaEstudiantes::class)
            ->set('data.archivo', $this->excel([
                ['Código personal', 'Nombre', 'Apellido', 'Notas que se ignoran'],
                ['C-901', ' Ana ', 'Carga', 'columna D'],
                [902, 'Beto', 'Carga'],
                ['C-900', 'Otra', 'Persona'],
                ['C-903', '', 'SinNombre'],
                [],
                ['C-904', 'Dani', 'Repetida'],
                ['c-904', 'Eli', 'Repetida'],
                ['C-905', 'Fer', 'Carga', 'x', 'y', 'z'],
            ]))
            ->assertNotified('7 estudiantes leídos');

        $filas = $this->filas($pagina);
        $this->assertSame(['C-901', '902', 'C-900', 'C-903', 'C-904', 'c-904', 'C-905'], array_map('strval', array_keys($filas)));
        $this->assertSame('902', $filas['902']['codigo']); // el número del Excel llega como texto
        $this->assertSame('Ana', $filas['C-901']['nombre']);
        $this->assertArrayNotHasKey('notas', $filas['C-901']);
        $this->assertSame(CargaEstudiantesService::LISTA, $filas['C-901']['estado']);
        $this->assertSame(CargaEstudiantesService::LISTA, $filas['902']['estado']);
        $this->assertStringContainsString('Ya existe un estudiante con este código (Ya Existía)', $filas['C-900']['estado']);
        $this->assertSame('Falta el nombre.', $filas['C-903']['estado']);
        $this->assertSame('El código se repite en otra fila.', $filas['C-904']['estado']);
        $this->assertSame('El código se repite en otra fila.', $filas['c-904']['estado']);
        $pagina->assertSee('Crear 3 estudiantes');

        // Se corrige en la tabla: el nombre que faltaba y el código repetido.
        $claves = array_keys($pagina->get('filas'));
        $pagina->set("filas.{$claves[3]}.nombre", 'Gabi')
            ->set("filas.{$claves[5]}.codigo", 'C-906');
        $filas = $this->filas($pagina);
        $this->assertSame(CargaEstudiantesService::LISTA, $filas['C-903']['estado']);
        $this->assertSame(CargaEstudiantesService::LISTA, $filas['C-904']['estado']);
        $this->assertSame(CargaEstudiantesService::LISTA, $filas['C-906']['estado']);

        // Una fila agregada a mano empieza vacía y se puede quitar.
        $pagina->call('agregarFila');
        $nueva = array_key_last($pagina->get('filas'));
        $this->assertSame('Falta el código personal. Falta el nombre. Falta el apellido.', $pagina->get("filas.{$nueva}.estado"));
        $pagina->call('quitarFila', $nueva);
        $this->assertCount(7, $pagina->get('filas'));

        // Alguien crea C-905 cuando la carga ya empezó: la base lo rechaza y la fila se queda con el motivo.
        $pagina->call('iniciarCarga');
        Estudiante::query()->create(['Codigo_personal' => 'C-905', 'Nombre' => 'Otro', 'Apellido' => 'Usuario']);
        $pagina->call('crearLote');

        $this->assertSame(['C-900', 'C-905'], array_keys($this->filas($pagina)));
        $this->assertSame('Ya existe un estudiante con este código.', $this->filas($pagina)['C-905']['estado']);
        $pagina->assertNotified('5 estudiantes creados');

        $creados = Estudiante::query()->whereIn('Codigo_personal', ['C-901', '902', 'C-903', 'C-904', 'C-906'])->orderBy('Codigo_personal')->get();
        $this->assertCount(5, $creados);
        $this->assertSame('Ana', $creados->firstWhere('Codigo_personal', 'C-901')->Nombre);
        $this->assertSame(1, (int) $creados->firstWhere('Codigo_personal', '902')->Estado);

        // Lo que queda en la tabla no se puede crear hasta corregirlo.
        $pagina->assertSee('Crear 0 estudiantes')
            ->callAction(TestAction::make('descartar')->schemaComponent('acciones', schema: 'content'))
            ->assertSet('filas', []);
    }

    public function test_03_crea_por_lotes_se_puede_retomar_y_rechaza_archivos_que_no_son_excel(): void
    {
        $filas = [['Código personal', 'Nombre', 'Apellido']];
        foreach (range(1, 23) as $i) {
            $filas[] = [sprintf('L-%03d', $i), "Nombre {$i}", 'Lote'];
        }

        $pagina = Livewire::test(CargaEstudiantes::class)
            ->set('data.archivo', $this->excel($filas))
            ->call('iniciarCarga')
            ->assertSee('Creando… faltan 23')
            ->call('crearLote');
        $this->assertCount(13, $pagina->get('filas'));
        $pagina->assertSee('Creando… faltan 13')->call('crearLote');
        $this->assertCount(3, $pagina->get('filas'));
        $pagina->call('crearLote')->assertSet('filas', [])->assertNotified('23 estudiantes creados');
        $this->assertSame(23, Estudiante::query()->where('Codigo_personal', 'like', 'L-%')->count());

        // Si una petición falla a medio camino, la carga se detiene y lo que faltaba se puede seguir creando.
        $filas = [['Código personal', 'Nombre', 'Apellido']];
        foreach (range(1, 12) as $i) {
            $filas[] = [sprintf('M-%03d', $i), "Nombre {$i}", 'Detenida'];
        }
        Livewire::test(CargaEstudiantes::class)
            ->set('data.archivo', $this->excel($filas))
            ->call('iniciarCarga')
            ->call('crearLote')
            ->call('detenerCarga')
            ->assertNotified('10 estudiantes creados')
            ->assertSet('cola', [])
            ->assertSee('Crear 2 estudiantes')
            ->call('iniciarCarga')
            ->call('crearLote')
            ->assertSet('filas', [])
            ->assertNotified('2 estudiantes creados');
        $this->assertSame(12, Estudiante::query()->where('Codigo_personal', 'like', 'M-%')->count());

        Livewire::test(CargaEstudiantes::class)
            ->set('data.archivo', UploadedFile::fake()->createWithContent('alumnos.csv', "C-1,Ana,Uno\n"))
            ->assertNotified('No se pudo leer el archivo')
            ->assertSet('filas', []);
    }

    public function test_04_quien_puede_cargar_estudiantes(): void
    {
        $this->get(CargaEstudiantes::getUrl())->assertOk();
        Livewire::test(ListEstudiantes::class)->assertActionVisible('cargaExcel');

        $this->como('direccion-carga@colegio.local', [Rol::Direccion]);
        $this->get(CargaEstudiantes::getUrl())->assertForbidden();
    }
}
