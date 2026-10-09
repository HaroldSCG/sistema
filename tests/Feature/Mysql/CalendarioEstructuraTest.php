<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Filament\Pages\BimestresJornada;
use App\Filament\Resources\CarreraResource\Pages\ManageCarreras;
use App\Filament\Resources\CicloEscolarResource\Pages\ListCiclosEscolares;
use App\Filament\Resources\DiaNoLaborableResource\Pages\ListDiasNoLaborables;
use App\Filament\Resources\DiaNoLaborableResource\Widgets\CalendarioNoLaborable;
use App\Filament\Resources\GradoSeccionResource\Pages\CreateGradoSeccion;
use App\Filament\Resources\GradoSeccionResource\Pages\ListGradoSecciones;
use App\Filament\Resources\JornadaResource\Pages\CreateJornada;
use App\Filament\Resources\JornadaResource\Pages\EditJornada;
use App\Filament\Resources\NivelAcademicoResource\Pages\ManageNivelesAcademicos;
use App\Models\Carrera;
use App\Models\DiaNoLaborableJornada;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Services\ProcedimientosService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Meta 3 de punta a punta contra MySQL real: años, bimestres, feriados,
 * jornadas, niveles, carreras y secciones, con los triggers y sp_* reales.
 *
 * Solo corre con MYSQL_PRUEBAS=1 y sobre una base asistencia_qr recién
 * cargada con los scripts de database/bd/mysql y las migraciones, porque
 * crea datos que la base no deja borrar (años 2026 y 2027). Nunca contra la
 * base con datos reales:
 *
 *   MYSQL_PRUEBAS=1 DB_CONNECTION=mysql DB_DATABASE=asistencia_qr php artisan test tests/Feature/Mysql
 */
class CalendarioEstructuraTest extends TestCase
{
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL: active MYSQL_PRUEBAS=1 con una base recién cargada.');
        }

        $this->admin = User::query()->firstOrCreate(['email' => 'admin@colegio.local'], ['name' => 'Admin', 'password' => 'secreto123']);
        $this->admin->syncRoles([Rol::Administrador->value]);
        $this->actingAs($this->admin);
    }

    public function test_01_paginas_cargan(): void
    {
        foreach (['anios-academicos', 'bimestres-por-jornada', 'feriados', 'jornadas', 'jornadas/create', 'niveles', 'carreras', 'secciones', 'secciones/create'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertOk();
        }
    }

    public function test_02_secretaria_no_entra(): void
    {
        $s = User::query()->firstOrCreate(['email' => 'secre@colegio.local'], ['name' => 'Secre', 'password' => 'secreto123']);
        $s->syncRoles([Rol::Secretaria->value]);
        $this->actingAs($s);
        foreach (['anios-academicos', 'bimestres-por-jornada', 'feriados', 'jornadas', 'niveles', 'carreras', 'secciones'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertForbidden();
        }
    }

    public function test_03_crear_anios(): void
    {
        Livewire::test(ListCiclosEscolares::class)
            ->callAction('crear', data: ['anio' => 2026])->assertHasNoActionErrors();
        Livewire::test(ListCiclosEscolares::class)
            ->callAction('crear', data: ['anio' => 2027])->assertHasNoActionErrors();
        Livewire::test(ListCiclosEscolares::class)
            ->callAction('crear', data: ['anio' => 2026])->assertHasActionErrors(['anio']);
        $this->assertSame(2, DB::table('Ciclo_escolar')->count());
        $this->assertSame(8, DB::table('Periodo_acad')->count());
        $this->assertSame(32, DB::table('Periodo_jornada')->count());
        $this->get('/admin/anios-academicos')->assertOk()->assertSee('Matutina: 0/4');
    }

    public function test_04_bimestres(): void
    {
        $fechas = [
            'b1_inicio' => '2026-01-05', 'b1_fin' => '2026-03-20',
            'b2_inicio' => '2026-03-21', 'b2_fin' => '2026-05-15',
            'b3_inicio' => '2026-05-16', 'b3_fin' => '2026-07-31',
            'b4_inicio' => '2026-08-01', 'b4_fin' => '2026-10-30',
        ];
        foreach (Jornada::all() as $j) {
            Livewire::withQueryParams(['anio' => 2026])->test(BimestresJornada::class)
                ->callTableAction('configurar', $j, data: $fechas)
                ->assertHasNoTableActionErrors();
        }
        $this->assertSame(16, DB::table('Periodo_jornada')->whereNotNull('Fecha_inicio')->count());
        // Hueco entre bimestres: lo rechaza el SP y la página lo notifica.
        Livewire::withQueryParams(['anio' => 2026])->test(BimestresJornada::class)
            ->callTableAction('configurar', Jornada::first(), data: array_merge($fechas, ['b2_inicio' => '2026-03-25']))
            ->assertNotified('No se pudo completar la operación');
        $this->assertSame('2026-03-21', DB::table('Periodo_jornada as pj')->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
            ->where('p.Anio', 2026)->where('p.Unidad', 2)->where('pj.ID_jornada', Jornada::first()->ID_jornada)->value('pj.Fecha_inicio'));
        // Autocompletar el inicio del siguiente bimestre.
        Livewire::withQueryParams(['anio' => 2026])->test(BimestresJornada::class)
            ->mountTableAction('configurar', Jornada::first())
            ->setTableActionData(['b1_fin' => '2026-03-27'])
            ->assertTableActionDataSet(['b2_inicio' => '2026-03-28']);
        $this->get('/admin/bimestres-por-jornada?anio=2026')->assertOk()->assertSee('05/01 – 20/03');
        $this->get('/admin/anios-academicos')->assertSee('Matutina: 4/4');
    }

    public function test_05_feriados(): void
    {
        Livewire::test(ListDiasNoLaborables::class)
            ->callAction('registrar', data: ['jornada' => 'todas', 'fecha' => '2026-09-15', 'tipo' => 'FERIADO', 'motivo' => 'Independencia'])
            ->assertHasNoActionErrors();
        $this->assertSame(4, DiaNoLaborableJornada::query()->where('Estado', 1)->count());

        Livewire::test(ListDiasNoLaborables::class)
            ->callAction('registrar', data: ['jornada' => (string) Jornada::first()->ID_jornada, 'fecha' => '2026-10-20', 'tipo' => 'SUSPENSION', 'motivo' => 'Revolución'])
            ->assertHasNoActionErrors();

        $dia = DiaNoLaborableJornada::query()->where('Fecha', '2026-09-15')->first();
        Livewire::test(ListDiasNoLaborables::class)
            ->callTableAction('anular', $dia, data: ['motivo' => 'Se trasladó', 'todas' => true])
            ->assertHasNoTableActionErrors()
            ->assertNotified();
        $this->assertSame(4, DiaNoLaborableJornada::query()->where('Fecha', '2026-09-15')->where('Estado', 2)->whereNotNull('Usuario_anulacion')->count());
        $this->assertSame('admin@colegio.local', DiaNoLaborableJornada::query()->where('Fecha', '2026-09-15')->value('Usuario_anulacion'));
        $this->get('/admin/feriados')->assertOk()->assertSee('Revolución');
        Livewire::test(CalendarioNoLaborable::class)
            ->set('mes', '2026-10')
            ->assertSee('Octubre 2026')
            ->assertSee('Revolución')
            ->call('mesAnterior')
            ->assertSee('Septiembre 2026')
            ->assertDontSee('Independencia');
    }

    public function test_06_jornadas(): void
    {
        Livewire::test(CreateJornada::class)
            ->fillForm(['Nombre_jornada' => 'Nocturna', 'Hora_inicio' => '18:30', 'Hora_fin' => '21:30', 'Tolerancia_min' => 10, 'Anticipacion_min' => 30, 'dias' => [1, 2, 3]])
            ->call('create')->assertHasNoFormErrors();
        $j = Jornada::query()->firstWhere('Nombre_jornada', 'Nocturna');
        $this->assertSame([1, 2, 3], DB::table('Jornada_dia')->where('ID_jornada', $j->ID_jornada)->where('Activo', 1)->orderBy('Dia_semana')->pluck('Dia_semana')->map(fn ($d) => (int) $d)->all());
        // El trigger crea sus filas de bimestres en los años existentes.
        $this->assertSame(8, DB::table('Periodo_jornada')->where('ID_jornada', $j->ID_jornada)->count());

        Livewire::test(EditJornada::class, ['record' => $j->getRouteKey()])
            ->assertFormSet(['dias' => [1, 2, 3]])
            ->fillForm(['dias' => [2, 4]])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame([2, 4], DB::table('Jornada_dia')->where('ID_jornada', $j->ID_jornada)->where('Activo', 1)->orderBy('Dia_semana')->pluck('Dia_semana')->map(fn ($d) => (int) $d)->all());
        $this->assertSame(2, DB::table('Jornada_dia')->where('ID_jornada', $j->ID_jornada)->where('Activo', 2)->count());

        Livewire::test(CreateJornada::class)
            ->fillForm(['Nombre_jornada' => 'Mala', 'Hora_inicio' => '10:00', 'Hora_fin' => '09:00', 'Tolerancia_min' => 10, 'Anticipacion_min' => 30, 'dias' => [1]])
            ->call('create')->assertHasFormErrors(['Hora_fin']);
        $this->get("/admin/jornadas/{$j->ID_jornada}/edit")->assertOk()->assertSee('Presente hasta 18:40');
    }

    public function test_07_niveles_y_carreras(): void
    {
        $nivel = NivelAcademico::query()->firstWhere('Codigo_nivel', 'BAS');
        Livewire::test(ManageNivelesAcademicos::class)
            ->callTableAction('edit', $nivel, data: ['Nombre_nivel' => 'Básicos'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('Básicos', $nivel->refresh()->Nombre_nivel);
        Livewire::test(ManageNivelesAcademicos::class)->assertActionDoesNotExist('create');

        Livewire::test(ManageCarreras::class)->callAction('create', data: ['Nombre_carrera' => 'Perito Contador'])->assertHasNoActionErrors();
        Livewire::test(ManageCarreras::class)->callAction('create', data: ['Nombre_carrera' => 'Bachillerato en Computación'])->assertHasNoActionErrors();
        Livewire::test(ManageCarreras::class)->callAction('create', data: ['Nombre_carrera' => 'Perito Contador'])->assertHasActionErrors(['Nombre_carrera']);
        $bach = Carrera::query()->firstWhere('Nombre_carrera', 'Bachillerato en Computación');
        Livewire::test(ManageCarreras::class)->callTableAction('cambiarEstado', $bach)->assertHasNoTableActionErrors();
        $this->assertSame(2, $bach->refresh()->Estado);
    }

    public function test_08_secciones(): void
    {
        $pri = NivelAcademico::query()->firstWhere('Codigo_nivel', 'PRI')->ID_nivel;
        $div = NivelAcademico::query()->firstWhere('Codigo_nivel', 'DIV')->ID_nivel;
        $mat = Jornada::query()->firstWhere('Nombre_jornada', 'Matutina')->ID_jornada;
        $perito = Carrera::query()->firstWhere('Nombre_carrera', 'Perito Contador')->ID_carrera;
        $bach = Carrera::query()->firstWhere('Nombre_carrera', 'Bachillerato en Computación')->ID_carrera;

        Livewire::test(CreateGradoSeccion::class)
            ->fillForm(['Anio' => 2026, 'ID_jornada' => $mat, 'ID_nivel' => $pri, 'Grado' => 1, 'Seccion' => 'a'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertTrue(GradoSeccion::query()->where(['Anio' => 2026, 'Seccion' => 'A', 'Grado' => 1])->exists());

        // Repetida
        Livewire::test(CreateGradoSeccion::class)
            ->fillForm(['Anio' => 2026, 'ID_jornada' => $mat, 'ID_nivel' => $pri, 'Grado' => 1, 'Seccion' => 'A'])
            ->call('create')->assertHasFormErrors(['Seccion']);
        // DIV sin carrera
        Livewire::test(CreateGradoSeccion::class)
            ->fillForm(['Anio' => 2026, 'ID_jornada' => $mat, 'ID_nivel' => $div, 'Grado' => 1, 'Seccion' => 'A'])
            ->call('create')->assertHasFormErrors(['ID_carrera']);
        Livewire::test(CreateGradoSeccion::class)
            ->fillForm(['Anio' => 2026, 'ID_jornada' => $mat, 'ID_nivel' => $div, 'Grado' => 1, 'Seccion' => 'A', 'ID_carrera' => $perito])
            ->call('create')->assertHasNoFormErrors();
        // Carrera inactiva no se ofrece
        Livewire::test(CreateGradoSeccion::class)
            ->fillForm(['Anio' => 2026, 'ID_jornada' => $mat, 'ID_nivel' => $div, 'Grado' => 2, 'Seccion' => 'A', 'ID_carrera' => $bach])
            ->call('create')->assertHasFormErrors(['ID_carrera']);
        // Grado fuera del nivel
        Livewire::test(CreateGradoSeccion::class)
            ->fillForm(['Anio' => 2026, 'ID_jornada' => $mat, 'ID_nivel' => $div, 'Grado' => 5, 'Seccion' => 'B', 'ID_carrera' => $perito])
            ->call('create')->assertHasFormErrors(['Grado']);

        $this->get('/admin/secciones')->assertOk()
            ->assertSee('1ro Primaria, Sección A (2026)')
            ->assertSee('4to Diversificado - Perito Contador, Sección A (2026)');

        $s = GradoSeccion::query()->where(['Anio' => 2026, 'Grado' => 1, 'ID_nivel' => $pri])->first();
        $this->get("/admin/secciones/{$s->ID_gradoseccion}")->assertOk()->assertSee('Sin estudiantes inscritos');
        $this->get("/admin/secciones/{$s->ID_gradoseccion}/edit")->assertOk();

        Livewire::test(ListGradoSecciones::class)
            ->callAction('copiar', data: ['origen' => 2026, 'destino' => 2027])
            ->assertHasNoActionErrors();
        $this->assertSame(2, GradoSeccion::query()->where('Anio', 2027)->count());
        Livewire::test(ListGradoSecciones::class)
            ->callAction('copiar', data: ['origen' => 2026, 'destino' => 2027])
            ->assertHasNoActionErrors();
        $this->assertSame(2, GradoSeccion::query()->where('Anio', 2027)->count());
    }

    public function test_09_seccion_con_estudiante_queda_fija(): void
    {
        $s = GradoSeccion::query()->where(['Anio' => 2026, 'Grado' => 1])->orderBy('ID_gradoseccion')->first();
        DB::table('Estudiante')->insert(['Codigo_personal' => 'E-001', 'Nombre' => 'Ana', 'Apellido' => 'López']);
        $idEst = DB::table('Estudiante')->value('ID_estudiante');
        app(ProcedimientosService::class)->inscribirEstudiante($idEst, $s->ID_gradoseccion, '2026-02-01');

        $this->get("/admin/secciones/{$s->ID_gradoseccion}")->assertOk()->assertSee('Ana')->assertSee('ya no se puede cambiar');
        $this->get("/admin/secciones/{$s->ID_gradoseccion}/edit")->assertForbidden();
        $this->get('/admin/secciones?tableFilters[Anio][value]=2026')->assertOk();
        Livewire::test(ListGradoSecciones::class)
            ->filterTable('Anio', 2026)
            ->assertTableActionHidden('delete', $s)
            ->assertTableActionHidden('edit', $s)
            ->assertCanSeeTableRecords([$s]);
    }
}
