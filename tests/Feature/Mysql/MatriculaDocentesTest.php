<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Filament\Pages\EscanearQr;
use App\Filament\Pages\InscripcionMasiva;
use App\Filament\Pages\MisSecciones;
use App\Filament\Pages\TableroAsignaciones;
use App\Filament\Resources\DocenteGuiaResource\Pages\ListDocentesGuia;
use App\Filament\Resources\EstudianteResource\Pages\CreateEstudiante;
use App\Filament\Resources\EstudianteResource\Pages\ListEstudiantes;
use App\Filament\Resources\EstudianteResource\Pages\ViewEstudiante;
use App\Models\AsignacionDocente;
use App\Models\CicloEscolar;
use App\Models\DocenteGuia;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Services\ProcedimientosService;
use App\Services\UsuarioDocenteService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Meta 4 de punta a punta contra MySQL real: estudiantes, matrícula,
 * inscripción masiva, docentes guía, tablero de asignaciones y el alcance
 * del docente. Mismas condiciones que CalendarioEstructuraTest: solo con
 * MYSQL_PRUEBAS=1 y una base recién cargada. Usa fechas del año en curso,
 * así que necesita que hoy esté entre marzo y noviembre.
 */
class MatriculaDocentesTest extends TestCase
{
    protected User $admin;

    protected int $anio;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL: active MYSQL_PRUEBAS=1 con una base recién cargada.');
        }

        if (now()->month < 3 || now()->month > 11) {
            $this->markTestSkipped('Las fechas de prueba necesitan que hoy esté entre marzo y noviembre.');
        }

        $this->anio = (int) now()->year;
        $this->admin = User::query()->firstOrCreate(['email' => 'admin@colegio.local'], ['name' => 'Admin', 'password' => 'secreto123']);
        $this->admin->syncRoles([Rol::Administrador->value]);
        $this->base();
        $this->actingAs($this->admin);
    }

    /** Años, secciones, docentes y estudiantes que usan las pruebas. */
    protected function base(): void
    {
        foreach ([$this->anio, $this->anio + 1] as $anio) {
            if (! CicloEscolar::query()->whereKey($anio)->exists()) {
                app(ProcedimientosService::class)->crearAnioAcademico($anio);
            }
        }

        $pri = NivelAcademico::query()->where('Codigo_nivel', 'PRI')->value('ID_nivel');
        $mat = Jornada::query()->where('Nombre_jornada', 'Matutina')->value('ID_jornada');
        foreach ([[$this->anio, 'X'], [$this->anio, 'Y'], [$this->anio + 1, 'X']] as [$anio, $letra]) {
            GradoSeccion::query()->firstOrCreate(['Anio' => $anio, 'ID_nivel' => $pri, 'Grado' => 3, 'Seccion' => $letra, 'ID_jornada' => $mat]);
        }

        foreach (['doc1' => 'Marta', 'doc2' => 'Luis'] as $codigo => $nombre) {
            if (! User::query()->where('email', "{$codigo}@colegio.local")->exists()) {
                app(UsuarioDocenteService::class)->crear([
                    'email' => "{$codigo}@colegio.local",
                    'password' => 'secreto123',
                    'roles' => [],
                    'es_docente' => true,
                    'docente' => ['Nombre' => $nombre, 'Apellido' => 'Prueba', 'Codigo_docente' => strtoupper($codigo)],
                ]);
            }
        }

        foreach (['E-101' => 'Bea', 'E-102' => 'Carlos', 'E-103' => 'Dora', 'E-104' => 'Elio'] as $codigo => $nombre) {
            Estudiante::query()->firstOrCreate(['Codigo_personal' => $codigo], ['Nombre' => $nombre, 'Apellido' => 'Matrícula']);
        }
    }

    protected function seccion(string $letra, ?int $anio = null): GradoSeccion
    {
        return GradoSeccion::query()->where(['Anio' => $anio ?? $this->anio, 'Grado' => 3, 'Seccion' => $letra])->firstOrFail();
    }

    protected function estudiante(string $codigo): Estudiante
    {
        return Estudiante::query()->where('Codigo_personal', $codigo)->firstOrFail();
    }

    protected function docente(string $codigo): DocenteGuia
    {
        return DocenteGuia::query()->where('Codigo_docente', strtoupper($codigo))->firstOrFail();
    }

    protected function vigente(Estudiante $estudiante): ?object
    {
        return DB::table('v_historial_estudiante')->where('ID_estudiante', $estudiante->ID_estudiante)->where('Vigente', 1)->first();
    }

    /**
     * Entra como otro usuario. Limpia la sesión: AuthenticateSession cierra
     * la sesión si el hash de contraseña guardado es de otro usuario.
     */
    protected function como(string $email, array $roles): void
    {
        $usuario = User::query()->firstOrCreate(['email' => $email], ['name' => $email, 'password' => 'secreto123']);
        $usuario->syncRoles(array_map(fn (Rol $r) => $r->value, $roles));
        $this->flushSession();
        $this->actingAs($usuario);
    }

    public function test_01_paginas_cargan(): void
    {
        $e = $this->estudiante('E-101');
        $d = $this->docente('doc1');
        foreach (['estudiantes', 'estudiantes/create', "estudiantes/{$e->getKey()}", "estudiantes/{$e->getKey()}/edit",
            'inscripcion-masiva', 'docentes', "docentes/{$d->getKey()}", 'asignaciones'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertOk();
        }
        $this->get('/admin/mis-secciones')->assertForbidden();
        $this->get('/admin/docentes/create')->assertNotFound();
    }

    public function test_02_permisos_por_rol(): void
    {
        $e = $this->estudiante('E-101');

        $this->como('direccion@colegio.local', [Rol::Direccion]);
        $this->get('/admin/estudiantes')->assertOk();
        $this->get("/admin/estudiantes/{$e->getKey()}")->assertOk();
        $this->get('/admin/docentes')->assertOk();
        foreach (['estudiantes/create', "estudiantes/{$e->getKey()}/edit", 'inscripcion-masiva', 'asignaciones'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertForbidden();
        }
        Livewire::test(ListEstudiantes::class)->assertTableActionHidden('inscribir', $e);

        $this->como('secre@colegio.local', [Rol::Secretaria]);
        foreach (['estudiantes', 'estudiantes/create', 'inscripcion-masiva', 'docentes'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertOk();
        }
        $this->get('/admin/asignaciones')->assertForbidden();
        Livewire::test(ListEstudiantes::class)->assertTableActionVisible('inscribir', $e);

        // El Lector QR solo abre la pantalla de escaneo (meta 11).
        $this->como('lector@colegio.local', [Rol::LectorQr]);
        $this->get('/admin/estudiantes')->assertRedirect(EscanearQr::getUrl());
    }

    public function test_03_crear_e_inscribir(): void
    {
        Livewire::test(CreateEstudiante::class)
            ->fillForm(['Codigo_personal' => 'E-105', 'Nombre' => 'Fito', 'Apellido' => 'Matrícula'])
            ->call('create')
            ->assertHasNoFormErrors();
        Livewire::test(CreateEstudiante::class)
            ->fillForm(['Codigo_personal' => 'E-105', 'Nombre' => 'Otro', 'Apellido' => 'Igual'])
            ->call('create')
            ->assertHasFormErrors(['Codigo_personal']);

        $x = $this->seccion('X');
        $e = $this->estudiante('E-101');
        Livewire::test(ListEstudiantes::class)
            ->callTableAction('inscribir', $e, data: ['seccion' => $x->getKey(), 'fecha' => "{$this->anio}-02-02"])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Estudiante inscrito');
        $this->assertSame($x->getKey(), (int) $this->vigente($e)->ID_gradoseccion);

        // Segunda inscripción el mismo año: el sp la rechaza con su mensaje.
        Livewire::test(ViewEstudiante::class, ['record' => $e->getKey()])
            ->assertActionHidden('inscribir')
            ->assertActionVisible('trasladar')
            ->assertSee('Inscripciones');
        Livewire::test(ListEstudiantes::class)
            ->assertTableActionHidden('inscribir', $e)
            ->assertTableActionHidden('desactivar', $e)
            ->assertTableActionVisible('retirar', $e);
    }

    public function test_04_inscripcion_masiva(): void
    {
        $x = $this->seccion('X');
        $y = $this->seccion('Y');
        [$e101, $e102, $e103, $e104] = collect(['E-101', 'E-102', 'E-103', 'E-104'])->map(fn ($c) => $this->estudiante($c)->getKey())->all();
        $this->estudiante('E-103')->update(['Estado' => 2]);
        // E-104 se queda sin inscribir: la prueba 7 lo usa como estudiante ajeno al docente.
        $e106 = Estudiante::query()->firstOrCreate(['Codigo_personal' => 'E-106'], ['Nombre' => 'Gina', 'Apellido' => 'Matrícula'])->getKey();
        $inscribir = TestAction::make('inscribir')->schemaComponent('accionesInscribir', schema: 'form');
        $trasladar = TestAction::make('trasladarSeleccionados')->schemaComponent('accionesTrasladar', schema: 'form');

        // Sin sección destino todo lo demás está desactivado.
        $pagina = Livewire::test(InscripcionMasiva::class)
            ->assertFormFieldDisabled('seccion')
            ->assertFormFieldDisabled('fecha')
            ->assertFormFieldHidden('sinSeccion')
            ->assertFormFieldHidden('origen')
            ->assertActionDisabled($inscribir)
            ->assertActionDisabled($trasladar)
            ->assertSee('Elija primero la jornada y la sección destino.');

        // La sección se elige después de la jornada, y solo entre las de esa jornada.
        $pagina->fillForm(['jornada' => $x->ID_jornada])
            ->assertFormFieldEnabled('seccion')
            ->assertFormFieldExists('seccion', fn ($campo) => array_key_exists($x->getKey(), $campo->getOptions())
                && collect($campo->getOptions())->every(fn ($texto) => str_ends_with($texto, ' · '.$x->jornada->Nombre_jornada)))
            ->fillForm(['seccion' => $x->getKey(), 'fecha' => "{$this->anio}-02-02"])
            ->assertFormFieldEnabled('fecha')
            ->assertFormFieldVisible('sinSeccion');

        // La lista trae a los activos sin sección en el año: no a E-101 (inscrito en la prueba anterior) ni a E-103 (inactivo).
        $pagina->assertFormFieldExists('sinSeccion', function ($campo) use ($e101, $e102, $e103, $e104, $e106) {
            $opciones = $campo->getOptions();

            return isset($opciones[$e102], $opciones[$e104], $opciones[$e106]) && ! isset($opciones[$e101]) && ! isset($opciones[$e103])
                && $opciones[$e102] === 'E-102 · Matrícula, Carlos';
        });

        // E-101 se cuela en la selección: el sp lo rechaza y queda marcado con el motivo.
        $pagina->fillForm(['sinSeccion' => [$e102, $e106, $e101]])
            ->callAction($inscribir)
            ->assertNotified('2 de 3 estudiantes inscritos');
        $resultados = collect($pagina->get('resultados'))->keyBy('Codigo');
        $this->assertSame('Inscrito', $resultados['E-102']['Resultado']);
        $this->assertSame('Inscrito', $resultados['E-106']['Resultado']);
        $this->assertSame('No inscrito', $resultados['E-101']['Resultado']);
        $this->assertStringContainsString('ya está inscrito', $resultados['E-101']['Detalle']);
        $this->assertSame([$e101], $pagina->get('data.sinSeccion'));
        $pagina->assertFormFieldExists('sinSeccion', fn ($campo) => ! isset($campo->getOptions()[$e102]));

        // Traslado: destino Y, origen X; aparecen los inscritos en X.
        $manana = now()->addDay()->toDateString();
        $pagina = Livewire::test(InscripcionMasiva::class)
            ->fillForm(['jornada' => $y->ID_jornada])
            ->fillForm(['seccion' => $y->getKey(), 'fecha' => $manana])
            ->assertFormFieldExists('origen', fn ($campo) => array_key_exists($x->getKey(), $campo->getOptions())
                && ! array_key_exists($y->getKey(), $campo->getOptions()))
            ->assertFormFieldHidden('trasladar')
            ->fillForm(['origen' => $x->getKey()])
            ->assertFormFieldExists('trasladar', fn ($campo) => collect([$e101, $e102, $e106])->every(fn ($id) => isset($campo->getOptions()[$id]))
                && ! isset($campo->getOptions()[$e104]))
            ->fillForm(['trasladar' => [$e106]])
            ->callAction($trasladar)
            ->assertHasActionErrors(['motivo' => 'required'])
            ->callAction($trasladar, data: ['motivo' => 'Cambio de sección'])
            ->assertNotified('1 de 1 estudiantes trasladados');

        $ultima = DB::table('Historial_estudiante')->where('ID_estudiante', $e106)->orderByDesc('ID_historial')->first();
        $this->assertSame([$y->getKey(), $manana, 'TRASLADO'], [(int) $ultima->ID_gradoseccion, $ultima->Fecha_inicio, $ultima->Tipo_ingreso]);

        // Al cambiar de destino se limpian las listas.
        $pagina->set('data.seccion', $x->getKey())
            ->assertSet('data.origen', null)
            ->assertSet('data.trasladar', []);

        $this->estudiante('E-103')->update(['Estado' => 1]);
    }

    public function test_05_trasladar_retirar_y_activar(): void
    {
        // Traslado desde mañana: el evento de cierre puede haber generado ya
        // la ausencia de hoy en la sección actual, y eso impide trasladar hoy.
        $y = $this->seccion('Y');
        $e1 = $this->estudiante('E-101');
        $manana = now()->addDay()->toDateString();
        Livewire::test(ListEstudiantes::class)
            ->callTableAction('trasladar', $e1, data: ['seccion' => $y->getKey(), 'fecha' => $manana, 'motivo' => 'Cambio de sección'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Traslado registrado');
        $ultima = DB::table('Historial_estudiante')->where('ID_estudiante', $e1->getKey())->orderByDesc('ID_historial')->first();
        $this->assertSame([$y->getKey(), $manana, 'TRASLADO'], [(int) $ultima->ID_gradoseccion, $ultima->Fecha_inicio, $ultima->Tipo_ingreso]);

        $e2 = $this->estudiante('E-102');
        Livewire::test(ListEstudiantes::class)
            ->callTableAction('retirar', $e2, data: ['fecha' => now()->toDateString(), 'motivo' => 'Se mudó', 'desactivar' => true])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Retiro registrado');
        $this->assertSame(2, $e2->refresh()->Estado);

        Livewire::test(ListEstudiantes::class)
            ->filterTable('Estado', 2)
            ->assertTableActionVisible('activar', $e2)
            ->callTableAction('activar', $e2);
        $this->assertSame(1, $e2->refresh()->Estado);

        // Desactivar con inscripción abierta: el trigger lo impide y no se
        // ofrece la acción.
        Livewire::test(ListEstudiantes::class)->assertTableActionHidden('desactivar', $e1);
    }

    public function test_06_tablero_de_asignaciones(): void
    {
        $x = $this->seccion('X');
        $y = $this->seccion('Y');
        $d1 = $this->docente('doc1');
        $d2 = $this->docente('doc2');
        $inicio = "{$this->anio}-01-12";
        $futuro = now()->addDays(10)->toDateString();
        $fin = now()->addDays(5)->toDateString();

        Livewire::test(TableroAsignaciones::class)
            ->assertTableColumnStateSet('estado', 'Sin docente', $x)
            ->callTableAction('asignar', $x, data: ['docente' => $d1->getKey(), 'inicio' => $inicio])
            ->assertHasNoTableActionErrors()
            ->callTableAction('asignar', $y, data: ['docente' => $d2->getKey(), 'inicio' => $inicio])
            ->assertHasNoTableActionErrors();

        // Año siguiente: una asignación con fin queda programada; otra que se
        // traslapa la rechaza el trigger y el tablero muestra su mensaje.
        $proximo = $this->anio + 1;
        $x2 = $this->seccion('X', $proximo);
        Livewire::test(TableroAsignaciones::class)
            ->set('anio', $proximo)
            ->assertTableColumnStateSet('estado', 'Sin docente', $x2)
            ->callTableAction('asignar', $x2, data: ['docente' => $d1->getKey(), 'inicio' => "{$proximo}-01-11", 'fin' => "{$proximo}-06-30", 'motivo' => 'Medio año'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Asignación programada')
            ->assertTableColumnStateSet('estado', 'Solo programado', $x2)
            ->callTableAction('asignar', $x2, data: ['docente' => $d2->getKey(), 'inicio' => "{$proximo}-03-01"])
            ->assertNotified('No se pudo completar la operación');
        $this->assertSame(1, DB::table('Asignacion_docente')->where('ID_gradoseccion', $x2->getKey())->count());

        Livewire::test(TableroAsignaciones::class)
            ->assertTableColumnStateSet('estado', 'Con docente', $x)
            ->assertTableActionHidden('asignar', $x)
            ->assertTableActionHidden('cancelar', $x)
            ->callTableAction('cambiar', $x, data: ['docente' => $d2->getKey(), 'fecha' => $futuro, 'motivo' => 'Licencia'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Cambio programado');

        $tablero = Livewire::test(TableroAsignaciones::class)
            ->assertTableColumnStateSet('Docente_programado', 'Luis Prueba', $x)
            ->assertTableActionVisible('cancelar', $x)
            ->callTableAction('cancelar', $x, data: ['motivo' => 'Se canceló la licencia'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(4, (int) DB::table('Asignacion_docente')->where(['ID_gradoseccion' => $x->getKey(), 'ID_docente' => $d2->getKey()])->value('Estado'));

        // Quitar después del fin que dejó el cambio: no hay docente esa fecha.
        $tablero->callTableAction('quitar', $x, data: ['fecha' => Carbon::parse($futuro)->addDays(5)->toDateString(), 'motivo' => 'Renuncia'])
            ->assertNotified('No se pudo completar la operación');
        Livewire::test(TableroAsignaciones::class)
            ->callTableAction('quitar', $x, data: ['fecha' => $fin, 'motivo' => 'Renuncia'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Docente quitado');
        $this->assertSame($fin, DB::table('Asignacion_docente')->where(['ID_gradoseccion' => $x->getKey(), 'ID_docente' => $d1->getKey()])->value('Fecha_fin'));

        // Con fecha de fin, queda espacio para asignar a alguien después.
        Livewire::test(TableroAsignaciones::class)->assertTableActionVisible('asignar', $x);
    }

    public function test_07_docente_ve_solo_sus_secciones(): void
    {
        $doc1 = User::query()->where('email', 'doc1@colegio.local')->firstOrFail();
        $this->actingAs($doc1);

        $this->get('/admin/mis-secciones')->assertOk()->assertSee('3ro Primaria');
        foreach (['inscripcion-masiva', 'asignaciones', 'docentes', 'estudiantes/create'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertForbidden();
        }

        // E-104 nunca se inscribió: no es de sus estudiantes.
        $enX = Estudiante::query()->whereIn('ID_estudiante', DB::table('v_historial_estudiante')
            ->select('ID_estudiante')->where('Vigente', 1)->where('ID_gradoseccion', $this->seccion('X')->getKey()))->get();
        $this->assertNotEmpty($enX);
        $fuera = $this->estudiante('E-104');
        Livewire::test(ListEstudiantes::class)
            ->assertCanSeeTableRecords($enX)
            ->assertCanNotSeeTableRecords([$fuera]);
        $this->get("/admin/estudiantes/{$fuera->getKey()}")->assertNotFound();

        Livewire::test(MisSecciones::class)->assertCanSeeTableRecords(
            AsignacionDocente::query()->where('ID_docente', $this->docente('doc1')->getKey())->get(),
        );
    }

    public function test_08_docentes_guia_solo_lectura(): void
    {
        $d1 = $this->docente('doc1');
        Livewire::test(ListDocentesGuia::class)
            ->assertCanSeeTableRecords([$d1, $this->docente('doc2')])
            ->assertTableColumnStateSet('Secciones_vigentes', $this->seccionTexto('Y'), $this->docente('doc2'))
            ->assertActionDoesNotExist('create');

        $this->get("/admin/docentes/{$this->docente('doc2')->getKey()}")->assertOk()->assertSee('Cancelada');
    }

    protected function seccionTexto(string $letra): string
    {
        return DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$this->seccion($letra)->getKey()])->t;
    }
}
