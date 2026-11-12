<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Filament\Pages\BandejaSolicitudes;
use App\Filament\Pages\NuevaIncidencia;
use App\Filament\Pages\PunteosActitudinales;
use App\Filament\Resources\CategoriaIncidenciaResource\Pages\ManageCategoriasIncidencia;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Models\CicloEscolar;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\SolicitudActitudinal;
use App\Models\User;
use App\Models\Vistas\ResumenActitudinal;
use App\Models\Vistas\ResumenActitudinalAnual;
use App\Services\ActitudinalService;
use App\Services\ProcedimientosService;
use App\Services\UsuarioDocenteService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Meta 7 de punta a punta contra MySQL real: categorías, nueva incidencia,
 * bandeja, punteos por sección e inicializar bimestre. Mismas condiciones
 * que las otras pruebas de esta carpeta (MYSQL_PRUEBAS=1, base recién
 * cargada). Usa su propia jornada "Prueba M7" con los cuatro bimestres
 * cubriendo el año; las incidencias son de hoy.
 */
class PunteoActitudinalTest extends TestCase
{
    protected User $admin;

    protected int $anio;

    protected Jornada $jornada;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL: active MYSQL_PRUEBAS=1 con una base recién cargada.');
        }

        $this->anio = (int) now()->year;
        $this->admin = User::query()->firstOrCreate(['email' => 'admin@colegio.local'], ['name' => 'Admin', 'password' => 'secreto123']);
        $this->admin->syncRoles([Rol::Administrador->value]);
        $this->actingAs($this->admin);
        $this->base();
    }

    protected function base(): void
    {
        $sp = app(ProcedimientosService::class);

        if (! CicloEscolar::query()->whereKey($this->anio)->exists()) {
            $sp->crearAnioAcademico($this->anio);
        }

        $this->jornada = Jornada::query()->firstOrCreate(['Nombre_jornada' => 'Prueba M7'], [
            'Hora_inicio' => '07:00:00', 'Hora_fin' => '12:00:00', 'Tolerancia_min' => 10, 'Anticipacion_min' => 60,
        ]);
        foreach (range(1, 5) as $dia) {
            DB::table('Jornada_dia')->updateOrInsert(['ID_jornada' => $this->jornada->ID_jornada, 'Dia_semana' => $dia], ['Activo' => 1]);
        }

        if (! DB::table('Periodo_jornada')->where('ID_jornada', $this->jornada->ID_jornada)->whereNotNull('Fecha_inicio')->exists()) {
            $a = $this->anio;
            $sp->configurarBimestresJornada($a, $this->jornada->ID_jornada, [
                1 => ["{$a}-01-02", "{$a}-03-31"],
                2 => ["{$a}-04-01", "{$a}-06-30"],
                3 => ["{$a}-07-01", "{$a}-09-30"],
                4 => ["{$a}-10-01", "{$a}-12-31"],
            ]);
        }

        $pri = NivelAcademico::query()->where('Codigo_nivel', 'PRI')->value('ID_nivel');
        $y = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 6, 'Seccion' => 'Y', 'ID_jornada' => $this->jornada->ID_jornada]);
        $x = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 6, 'Seccion' => 'X', 'ID_jornada' => $this->jornada->ID_jornada]);

        foreach (['E-301' => [$y, 'Karla'], 'E-302' => [$y, 'Luis'], 'E-303' => [$x, 'Mara']] as $codigo => [$seccion, $nombre]) {
            $e = Estudiante::query()->firstOrCreate(['Codigo_personal' => $codigo], ['Nombre' => $nombre, 'Apellido' => 'Actitudinal']);
            if (! DB::table('Historial_estudiante')->where('ID_estudiante', $e->ID_estudiante)->exists()) {
                $sp->inscribirEstudiante($e->ID_estudiante, $seccion->ID_gradoseccion, now()->toDateString());
            }
        }

        if (! User::query()->where('email', 'doc7@colegio.local')->exists()) {
            app(UsuarioDocenteService::class)->crear([
                'email' => 'doc7@colegio.local', 'password' => 'secreto123', 'roles' => [], 'es_docente' => true,
                'docente' => ['Nombre' => 'Paula', 'Apellido' => 'Actitudinal', 'Codigo_docente' => 'DOC7'],
            ]);
            $sp->asignarDocente($y->ID_gradoseccion, DB::table('Docente_guia')->where('Codigo_docente', 'DOC7')->value('ID_docente'), "{$this->anio}-01-02");
        }

        CategoriaIncidenciaActitudinal::query()->firstOrCreate(
            ['Nombre_categoria' => 'Prueba fija M7'],
            ['Nivel_severidad' => 'MENOR', 'Puntos_min' => 0.50, 'Puntos_max' => 0.50],
        );
    }

    protected function estudiante(string $codigo): Estudiante
    {
        return Estudiante::query()->where('Codigo_personal', $codigo)->firstOrFail();
    }

    protected function categoria(string $nombre): CategoriaIncidenciaActitudinal
    {
        return CategoriaIncidenciaActitudinal::query()->where('Nombre_categoria', $nombre)->firstOrFail();
    }

    protected function seccion(string $letra): GradoSeccion
    {
        return GradoSeccion::query()->where(['Anio' => $this->anio, 'Grado' => 6, 'Seccion' => $letra])->firstOrFail();
    }

    protected function periodo(): int
    {
        return (int) DB::selectOne('SELECT fn_periodo_de_fecha(?, fn_hoy()) AS p', [$this->jornada->ID_jornada])->p;
    }

    protected function punteo(string $codigo): float
    {
        return (float) (DB::table('Actitudinal_est')
            ->where('ID_estudiante', $this->estudiante($codigo)->ID_estudiante)
            ->where('ID_periodo', $this->periodo())
            ->value('Punteo_actual') ?? 10);
    }

    protected function ultima(): SolicitudActitudinal
    {
        return SolicitudActitudinal::query()->latest('ID_solicitud')->firstOrFail();
    }

    /** Llena Nueva incidencia y la envía. */
    protected function solicitar(string $codigo, string $categoria, ?string $puntos = null, string $descripcion = 'Prueba'): Testable
    {
        $datos = ['estudiante' => $this->estudiante($codigo)->ID_estudiante, 'fecha' => now()->toDateString(), 'categoria' => $this->categoria($categoria)->ID_categoria];

        return Livewire::test(NuevaIncidencia::class)
            ->fillForm($datos + array_filter(['puntos' => $puntos, 'descripcion' => $descripcion]))
            ->callAction(TestAction::make('enviar')->schemaComponent('acciones', schema: 'content'));
    }

    protected function como(string $email, array $roles): void
    {
        $usuario = User::query()->firstOrCreate(['email' => $email], ['name' => $email, 'password' => 'secreto123']);
        $usuario->syncRoles(array_map(fn (Rol $r) => $r->value, $roles));
        $this->flushSession();
        $this->actingAs($usuario);
    }

    public function test_01_paginas_y_permisos(): void
    {
        foreach (['nueva-incidencia', 'solicitudes-actitudinales', 'punteos-actitudinales', 'categorias-incidencia'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertOk();
        }
        $this->get('/admin/estudiantes/'.$this->estudiante('E-301')->getKey())->assertSee('Registrar incidencia');
        $this->get('/admin')->assertSee(BandejaSolicitudes::getUrl());

        $this->como('direccion@colegio.local', [Rol::Direccion]);
        foreach (['nueva-incidencia', 'solicitudes-actitudinales', 'punteos-actitudinales'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertOk();
        }
        $this->get('/admin/categorias-incidencia')->assertForbidden();

        $this->como('secre@colegio.local', [Rol::Secretaria]);
        $this->get('/admin/punteos-actitudinales')->assertOk();
        $this->get('/admin/nueva-incidencia')->assertForbidden();
        $this->get('/admin/solicitudes-actitudinales')->assertForbidden();
    }

    public function test_02_categorias(): void
    {
        $datos = ['Nombre_categoria' => 'Prueba rango M7', 'Nivel_severidad' => 'MODERADA', 'Puntos_min' => 1, 'Puntos_max' => 2];

        Livewire::test(ManageCategoriasIncidencia::class)
            ->callAction('create', data: ['Puntos_min' => 3] + $datos)
            ->assertHasActionErrors(['Puntos_max' => 'gte']);
        Livewire::test(ManageCategoriasIncidencia::class)
            ->callAction('create', data: ['Puntos_min' => 0] + $datos)
            ->assertHasActionErrors(['Puntos_min']);
        Livewire::test(ManageCategoriasIncidencia::class)
            ->callAction('create', data: ['Nombre_categoria' => 'Falta grave'] + $datos)
            ->assertHasActionErrors(['Nombre_categoria' => 'unique']);

        if (! CategoriaIncidenciaActitudinal::query()->where('Nombre_categoria', 'Prueba rango M7')->exists()) {
            Livewire::test(ManageCategoriasIncidencia::class)->callAction('create', data: $datos)->assertHasNoActionErrors();
        }
        $rango = $this->categoria('Prueba rango M7');
        $this->assertSame('RESTA', $rango->Tipo_movimiento);

        // Sin solicitudes la severidad cambia y con ella suma o resta.
        Livewire::test(ManageCategoriasIncidencia::class)
            ->callTableAction('edit', $rango, data: ['Nivel_severidad' => 'RECONOCIMIENTO'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('SUMA', $rango->refresh()->Tipo_movimiento);

        Livewire::test(ManageCategoriasIncidencia::class)->callTableAction('cambiarEstado', $rango);
        $this->assertSame(2, $rango->refresh()->Estado);
        Livewire::test(NuevaIncidencia::class)->assertDontSee('Prueba rango M7')->assertSee('Prueba fija M7');
    }

    public function test_03_solicitar_y_aprobar(): void
    {
        $antes = $this->punteo('E-301');

        Livewire::test(NuevaIncidencia::class)
            ->fillForm(['estudiante' => $this->estudiante('E-301')->ID_estudiante, 'fecha' => now()->toDateString(), 'categoria' => $this->categoria('Prueba fija M7')->ID_categoria])
            ->assertFormSet(['puntos' => '0.50'])
            ->assertSee('Punteo actual')
            ->assertSee(number_format($antes - 0.5, 2));

        $this->solicitar('E-301', 'Prueba fija M7', descripcion: 'Uso de celular en clase')->assertNotified('Solicitud enviada');
        $solicitud = $this->ultima();
        $this->assertSame([1, 'admin@colegio.local', $this->periodo()], [$solicitud->Estado_solicitud, $solicitud->Usuario_solicitante, (int) $solicitud->ID_periodo]);
        $this->assertSame($antes, $this->punteo('E-301'), 'Solicitar no cambia el punteo.');

        $this->como('direccion@colegio.local', [Rol::Direccion]);
        Livewire::test(BandejaSolicitudes::class)
            ->assertCanSeeTableRecords([$solicitud])
            ->assertTableColumnStateSet('Punteo_actual', number_format($antes, 2).' → '.number_format($antes - 0.5, 2), $solicitud)
            ->callTableAction('aprobar', $solicitud, data: ['comentario' => 'Se habló con el estudiante'])
            ->assertNotified('Solicitud aprobada')
            // Una falta aprobada pregunta qué sigue: suspender o solo hacer el documento.
            ->assertActionMounted('siguientePaso');

        $this->assertSame(2, $solicitud->refresh()->Estado_solicitud);
        $this->assertSame($antes - 0.5, $this->punteo('E-301'));
        $resumen = ResumenActitudinal::query()->where('Codigo_personal', 'E-301')->where('ID_periodo', $this->periodo())->firstOrFail();
        $this->assertSame(number_format($antes - 0.5, 2), $resumen->Punteo_final);

        // Ya tiene solicitudes: la severidad queda fija aunque se envíe otra.
        $fija = $this->categoria('Prueba fija M7');
        $this->como('admin@colegio.local', [Rol::Administrador]);
        Livewire::test(ManageCategoriasIncidencia::class)
            ->callTableAction('edit', $fija, data: ['Nivel_severidad' => 'GRAVE', 'Descripcion' => 'Fija de prueba'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['MENOR', 'Fija de prueba'], [$fija->refresh()->Nivel_severidad, $fija->Descripcion]);

        // Varias a la vez, de la más antigua a la más reciente.
        $this->solicitar('E-301', 'Prueba fija M7')->assertNotified('Solicitud enviada');
        $primera = $this->ultima();
        $this->solicitar('E-301', 'Prueba fija M7')->assertNotified('Solicitud enviada');
        Livewire::test(BandejaSolicitudes::class)
            ->callTableBulkAction('aprobarVarias', [$primera, $this->ultima()])
            ->assertNotified('2 de 2 solicitudes aprobadas');
        $this->assertSame($antes - 1.5, $this->punteo('E-301'));
    }

    public function test_04_rechazar_y_fuera_de_rango(): void
    {
        $antes = $this->punteo('E-302');
        $this->solicitar('E-302', 'Falta moderada', '1.50')->assertNotified('Solicitud enviada');
        $solicitud = $this->ultima();

        Livewire::test(BandejaSolicitudes::class)
            ->callTableAction('rechazar', $solicitud, data: ['comentario' => ''])
            ->assertHasTableActionErrors(['comentario' => 'required']);
        Livewire::test(BandejaSolicitudes::class)
            ->callTableAction('rechazar', $solicitud, data: ['comentario' => 'No corresponde'])
            ->assertNotified('Solicitud rechazada');
        $this->assertSame([3, 'No corresponde'], [$solicitud->refresh()->Estado_solicitud, $solicitud->Comentario_resolucion]);
        Livewire::test(BandejaSolicitudes::class)
            ->assertCanNotSeeTableRecords([$solicitud])
            ->filterTable('estado', 3)
            ->assertCanSeeTableRecords([$solicitud])
            ->assertTableColumnVisible('Usuario_resolucion');
        $this->assertSame($antes, $this->punteo('E-302'));

        // Fuera del rango de la categoría: el formulario no la deja pasar.
        $this->solicitar('E-302', 'Falta moderada', '5')->assertHasFormErrors(['puntos']);

        // Sumar 2 a un punteo de 10: se advierte, se puede solicitar, no se puede aprobar.
        Livewire::test(NuevaIncidencia::class)
            ->fillForm(['estudiante' => $this->estudiante('E-302')->ID_estudiante, 'fecha' => now()->toDateString(), 'categoria' => $this->categoria('Reconocimiento')->ID_categoria, 'puntos' => '2'])
            ->assertSee('Al aprobarla quedaría en '.number_format($antes + 2, 2));
        $this->solicitar('E-302', 'Reconocimiento', '2')->assertNotified('Solicitud enviada');
        $exceso = $this->ultima();
        Livewire::test(BandejaSolicitudes::class)
            ->callTableAction('aprobar', $exceso)
            ->assertNotified('No se pudo completar la operación');
        $this->assertSame(1, $exceso->refresh()->Estado_solicitud);
        app(ProcedimientosService::class)->resolverIncidenciaActitudinal($exceso->ID_solicitud, false, 'Excede 10');
    }

    public function test_05_punteos_e_inicializar(): void
    {
        $periodo = $this->periodo();
        Livewire::test(PunteosActitudinales::class)
            ->callAction('inicializar', data: ['periodo' => $periodo])
            ->assertHasNoActionErrors()
            ->assertNotified();
        $this->assertSame(0, app(ActitudinalService::class)->sinPunteo($periodo, [$this->seccion('Y')->getKey(), $this->seccion('X')->getKey()]));

        $filas = ResumenActitudinal::query()->where('ID_periodo', $periodo)->whereIn('Codigo_personal', ['E-301', 'E-302', 'E-303'])->get()->keyBy('Codigo_personal');
        $this->assertCount(3, $filas);
        $this->assertSame('10.00', $filas['E-303']->Punteo_final);

        Livewire::test(PunteosActitudinales::class)
            ->assertSet('anio', $this->anio)
            ->set('tableRecordsPerPage', 50) // otras pruebas también inscriben estudiantes este año
            ->assertCanSeeTableRecords($filas->values())
            ->set('seccion', $this->seccion('Y')->getKey())
            ->assertCanSeeTableRecords([$filas['E-301'], $filas['E-302']])
            ->assertCanNotSeeTableRecords([$filas['E-303']])
            ->callTableAction('bitacora', $filas['E-301'])
            ->assertHasNoTableActionErrors();

        // La bitácora del bimestre: las tres aprobadas, la más reciente primero.
        $bitacora = app(ActitudinalService::class)->bitacora($this->estudiante('E-301')->ID_estudiante, $this->anio, $periodo);
        $this->assertSame(['Prueba fija M7'], array_values(array_unique(array_column($bitacora, 'Nombre_categoria'))));
        $this->assertSame(['-0.50', '-0.50', '-0.50'], array_column($bitacora, 'Movimiento'));
        $this->assertSame(['Prueba', 'Prueba', 'Se habló con el estudiante'], array_column($bitacora, 'Comentario'));
        $this->assertSame('8.50', (string) $bitacora[0]['Punteo_nuevo']);

        $anual = ResumenActitudinalAnual::query()->where('Anio', $this->anio)->where('Codigo_personal', 'E-301')->firstOrFail();
        Livewire::test(PunteosActitudinales::class)
            ->set('vista', 'anual')
            ->assertSee('Promedio')
            ->assertCanSeeTableRecords([$anual])
            ->assertTableColumnStateSet('Punteo', $anual->Promedio_punteo, $anual);

        $this->como('direccion@colegio.local', [Rol::Direccion]);
        Livewire::test(PunteosActitudinales::class)->assertActionHidden('inicializar');
    }

    public function test_06_docente_solo_sus_secciones(): void
    {
        $this->flushSession();
        $this->actingAs(User::query()->where('email', 'doc7@colegio.local')->firstOrFail());

        $this->get('/admin/nueva-incidencia')->assertOk();
        $this->get('/admin/punteos-actitudinales')->assertOk();
        $this->get('/admin/solicitudes-actitudinales')->assertForbidden();
        $this->get('/admin/categorias-incidencia')->assertForbidden();

        // Abrir la página con un estudiante de otra sección no lo preselecciona.
        Livewire::withQueryParams(['estudiante' => $this->estudiante('E-303')->ID_estudiante])
            ->test(NuevaIncidencia::class)
            ->assertFormSet(['estudiante' => null]);
        Livewire::withQueryParams(['estudiante' => $this->estudiante('E-301')->ID_estudiante])
            ->test(NuevaIncidencia::class)
            ->assertFormSet(['estudiante' => $this->estudiante('E-301')->ID_estudiante]);

        $total = SolicitudActitudinal::query()->count();
        $this->solicitar('E-303', 'Prueba fija M7')->assertNotified('No se pudo enviar');
        $this->assertSame($total, SolicitudActitudinal::query()->count());

        $this->solicitar('E-301', 'Prueba fija M7', descripcion: 'No entregó la tarea')->assertNotified('Solicitud enviada');
        $propia = $this->ultima();
        $this->assertSame('doc7@colegio.local', $propia->Usuario_solicitante);
        Livewire::test(NuevaIncidencia::class)->assertCanSeeTableRecords([$propia]);

        $filas = ResumenActitudinal::query()->where('ID_periodo', $this->periodo())->whereIn('Codigo_personal', ['E-301', 'E-303'])->get()->keyBy('Codigo_personal');
        Livewire::test(PunteosActitudinales::class)
            ->assertCanSeeTableRecords([$filas['E-301']])
            ->assertCanNotSeeTableRecords([$filas['E-303']])
            ->assertActionHidden('inicializar');
    }
}
