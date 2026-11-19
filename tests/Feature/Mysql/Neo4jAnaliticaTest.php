<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Events\DatosActualizados;
use App\Filament\Pages\Analitica\AnaliticaAlertas;
use App\Filament\Pages\Analitica\AnaliticaAsistencia;
use App\Filament\Pages\Analitica\AnaliticaConducta;
use App\Filament\Pages\Analitica\AnaliticaPatrones;
use App\Filament\Pages\EscanearQr;
use App\Filament\Pages\PanelDiario;
use App\Filament\Pages\SincronizacionNeo4j;
use App\Jobs\SincronizarNeo4jTiempoReal;
use App\Models\CicloEscolar;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Neo4j\Neo4jHttp;
use App\Services\ProcedimientosService;
use App\Services\SincronizacionNeo4jService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Meta 10 contra MySQL y Neo4j reales: la sincronización (comando y
 * página) lleva los datos a Neo4j, se reconstruye sola si MySQL se
 * recargó, la incremental recoge un cambio hecho en la app y los tableros
 * muestran las métricas.
 *
 * Usa el Neo4j de .env y lo vacía para cargarlo con esta base: córrala
 * contra un Neo4j de pruebas, con NEO4J_PRUEBAS=1 además de MYSQL_PRUEBAS=1.
 *
 * La jornada "Prueba M10" (07:00 a 23:59) solo tiene hábil el día de la
 * semana del último día lectivo antes de hoy; ese día E-501 llega a tiempo,
 * E-502 tarde y a E-503 lo deja ausente el cierre.
 */
class Neo4jAnaliticaTest extends TestCase
{
    protected User $admin;

    protected int $anio;

    protected Jornada $jornada;

    protected Carbon $dia;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || ! env('NEO4J_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL y Neo4j: active MYSQL_PRUEBAS=1 y NEO4J_PRUEBAS=1 con un Neo4j de pruebas.');
        }

        if (now()->hour >= 23 || now()->dayOfYear < 10) {
            $this->markTestSkipped('La jornada de prueba necesita un día lectivo de este año antes de hoy y que no sean más de las 23:00.');
        }

        $this->anio = (int) now()->year;
        $this->admin = $this->como('admin@colegio.local', [Rol::Administrador]);
        $this->base();
    }

    protected function base(): void
    {
        $sp = app(ProcedimientosService::class);

        if (! CicloEscolar::query()->whereKey($this->anio)->exists()) {
            $sp->crearAnioAcademico($this->anio);
        }

        $this->jornada = Jornada::query()->firstOrCreate(['Nombre_jornada' => 'Prueba M10'], [
            'Hora_inicio' => '07:00:00', 'Hora_fin' => '23:59:00', 'Tolerancia_min' => 30, 'Anticipacion_min' => 60,
        ]);

        if ($this->jornada->wasRecentlyCreated) {
            foreach (range(1, 7) as $dia) {
                DB::table('Jornada_dia')->updateOrInsert(['ID_jornada' => $this->jornada->ID_jornada, 'Dia_semana' => $dia], ['Activo' => 1]);
            }
            $a = $this->anio;
            $sp->configurarBimestresJornada($a, $this->jornada->ID_jornada, [
                1 => ["{$a}-01-02", "{$a}-03-31"],
                2 => ["{$a}-04-01", "{$a}-06-30"],
                3 => ["{$a}-07-01", "{$a}-09-30"],
                4 => ["{$a}-10-01", "{$a}-12-31"],
            ]);
        }

        // Último día lectivo antes de hoy; luego solo ese día de la semana queda hábil.
        $this->dia = now()->subDay()->startOfDay();
        while (DB::selectOne('SELECT fn_motivo_dia_no_lectivo(?, ?) AS m', [$this->jornada->ID_jornada, $this->dia->toDateString()])->m !== null) {
            $this->dia->subDay();
        }
        DB::table('Jornada_dia')->where('ID_jornada', $this->jornada->ID_jornada)
            ->where('Dia_semana', '<>', $this->dia->dayOfWeekIso)
            ->update(['Activo' => 2]);

        $pri = NivelAcademico::query()->where('Codigo_nivel', 'PRI')->value('ID_nivel');
        $seccion = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 6, 'Seccion' => 'N', 'ID_jornada' => $this->jornada->ID_jornada]);

        foreach (['E-501' => ['Rosa', '07:00:00'], 'E-502' => ['Tomás', '08:15:00'], 'E-503' => ['Vera', null]] as $codigo => [$nombre, $hora]) {
            $e = Estudiante::query()->firstOrCreate(['Codigo_personal' => $codigo], ['Nombre' => $nombre, 'Apellido' => 'Analítica']);
            if (! DB::table('Historial_estudiante')->where('ID_estudiante', $e->ID_estudiante)->exists()) {
                $sp->inscribirEstudiante($e->ID_estudiante, $seccion->ID_gradoseccion, $this->dia->toDateString());
                if ($hora) {
                    $sp->registrarAsistencia($e->ID_estudiante, $this->dia->toDateString().' '.$hora, 'Manual');
                }
            }
        }

        if (! DB::table('Asistencia')->where('ID_estudiante', $this->estudiante('E-503')->ID_estudiante)->exists()) {
            $sp->cerrarAsistenciaDia($this->jornada->ID_jornada, $this->dia->toDateString());
        }
    }

    protected function seccion(): GradoSeccion
    {
        return GradoSeccion::query()->where(['Anio' => $this->anio, 'Grado' => 6, 'Seccion' => 'N'])->firstOrFail();
    }

    protected function estudiante(string $codigo): Estudiante
    {
        return Estudiante::query()->where('Codigo_personal', $codigo)->firstOrFail();
    }

    protected function como(string $email, array $roles): User
    {
        $usuario = User::query()->firstOrCreate(['email' => $email], ['name' => $email, 'password' => 'secreto123']);
        $usuario->syncRoles(array_map(fn (Rol $r) => $r->value, $roles));
        $this->flushSession();
        $this->actingAs($usuario);

        return $usuario;
    }

    /** Estado de la asistencia del día de prueba según Neo4j. */
    protected function estadoEnNeo4j(string $codigo): ?string
    {
        return app(Neo4jHttp::class)->consultar(
            'MATCH (a:Asistencia {clave: $clave}) RETURN a.estado AS estado',
            ['clave' => $this->estudiante($codigo)->ID_estudiante.'|'.$this->dia->toDateString()],
        )[0]['estado'] ?? null;
    }

    public function test_01_la_sincronizacion_completa_lleva_los_datos_a_neo4j(): void
    {
        // Como si Neo4j se hubiera llenado desde otra carga de MySQL: se vacía y se carga de nuevo.
        app(Neo4jHttp::class)->consultar('MERGE (o:OrigenMysql {base: $base}) SET o.huella = $huella', [
            'base' => DB::connection()->getDatabaseName(),
            'huella' => json_encode(['Estudiante' => '1|2000-01-01 00:00:00']),
        ]);

        $this->artisan('neo4j:sincronizar', ['--completo' => true])
            ->expectsOutputToContain('MySQL se recargó')
            ->assertSuccessful();

        $this->assertSame('PRESENTE', $this->estadoEnNeo4j('E-501'));
        $this->assertSame('TARDE', $this->estadoEnNeo4j('E-502'));
        $this->assertSame('AUSENTE', $this->estadoEnNeo4j('E-503'));
        $this->assertSame(3, (int) app(Neo4jHttp::class)->consultar(
            'MATCH (:Seccion {idGradoSeccion: $id})<-[:EN_SECCION]-(:Inscripcion)<-[:TIENE_INSCRIPCION]-(e:Estudiante) RETURN count(e) AS n',
            ['id' => $this->seccion()->ID_gradoseccion],
        )[0]['n']);

        Livewire::test(SincronizacionNeo4j::class)
            ->call('cargar')
            ->assertOk()
            ->assertDontSee('No se puede conectar con Neo4j')
            ->assertDontSee('Faltan las vistas de exportación')
            ->assertSee('Desde cero')
            ->assertSee('Tarea programada')
            ->assertSee('Correcta')
            ->assertSee('Punteos actitudinales');
    }

    public function test_02_la_incremental_recoge_una_correccion_hecha_en_la_app(): void
    {
        $idAsistencia = DB::table('Asistencia')->where('ID_estudiante', $this->estudiante('E-502')->ID_estudiante)->value('ID_asistencia');
        app(ProcedimientosService::class)->corregirAsistencia($idAsistencia, '07:05:00', null, 'Llegó a tiempo, se anotó mal');

        Livewire::test(SincronizacionNeo4j::class)
            ->callAction('incremental')
            ->assertNotified('Sincronización terminada')
            ->assertSee('Incremental');

        $this->assertSame('PRESENTE', $this->estadoEnNeo4j('E-502'));
    }

    public function test_03_los_tableros_muestran_las_metricas_de_neo4j(): void
    {
        $seccion = $this->seccion();

        // E-501 y E-502 presentes (este último corregido en la prueba anterior), E-503 ausente.
        Livewire::test(AnaliticaAsistencia::class)
            ->call('cargar')
            ->set('seleccion.idGradoSeccion', $seccion->ID_gradoseccion)
            ->assertSee('6to Primaria, Sección N')
            ->assertSee("66.67\u{A0}%")
            ->assertSee("100.00\u{A0}%")
            ->assertDontSee('No se pudo consultar Neo4j');

        Livewire::test(AnaliticaAsistencia::class)
            ->call('cargar')
            ->set('seleccion.idGradoSeccion', $seccion->ID_gradoseccion)
            ->set('seleccion.agrupacion', 'DIA')
            ->assertSee($this->dia->format('d/m/Y'));

        Livewire::test(AnaliticaPatrones::class)
            ->call('cargar')
            ->set('seleccion.idGradoSeccion', $seccion->ID_gradoseccion)
            ->assertSee('Vera Analítica')
            ->assertSee('E-503');

        $pestanas = [
            [AnaliticaAsistencia::class, 'faltantes'],
            [AnaliticaConducta::class, 'incidencias'],
            [AnaliticaConducta::class, 'punteo'],
            [AnaliticaConducta::class, 'suspensiones'],
            [AnaliticaAlertas::class, null],
            [AnaliticaPatrones::class, 'parecidos'],
        ];
        foreach ($pestanas as [$tablero, $pestana]) {
            $prueba = Livewire::test($tablero)->call('cargar');
            if ($pestana) {
                $prueba->call('verPestana', $pestana)->assertSet('pestana', $pestana);
            }
            $prueba->assertOk()->assertDontSee('No se pudo consultar Neo4j');
        }
    }

    public function test_04_quien_ve_la_analitica_y_la_sincronizacion(): void
    {
        $this->get(AnaliticaAsistencia::getUrl())->assertOk();
        $this->get(SincronizacionNeo4j::getUrl())->assertOk();

        $this->como('direccion10@colegio.local', [Rol::Direccion]);
        $this->get(AnaliticaPatrones::getUrl())->assertOk();
        $this->get(SincronizacionNeo4j::getUrl())->assertForbidden();

        $this->como('secretaria10@colegio.local', [Rol::Secretaria]);
        $this->get(AnaliticaAsistencia::getUrl())->assertForbidden();

        $this->como('lector10@colegio.local', [Rol::LectorQr]);
        $this->get(AnaliticaAsistencia::getUrl())->assertRedirect(EscanearQr::getUrl());
    }

    public function test_05_sin_neo4j_las_paginas_lo_dicen(): void
    {
        config(['services.neo4j.url' => 'http://127.0.0.1:9']);
        $this->app->forgetInstance(Neo4jHttp::class);

        Livewire::test(AnaliticaAsistencia::class)
            ->call('cargar')
            ->assertSee('No se pudo consultar Neo4j')
            ->assertSee('Sin datos: Neo4j no respondió.');

        Livewire::test(SincronizacionNeo4j::class)
            ->call('cargar')
            ->assertSee('No se puede conectar con Neo4j')
            ->assertDontSee('Marcas de agua por paso')
            ->callAction('incremental')
            ->assertNotified('No se pudo sincronizar');
    }

    public function test_06_el_panel_grafica_las_jornadas_y_bimestres_elegidos(): void
    {
        $bimestre = (int) DB::table('Periodo_jornada')
            ->where('ID_jornada', $this->jornada->ID_jornada)
            ->where('Fecha_inicio', '<=', $this->dia->toDateString())
            ->where('Fecha_fin', '>=', $this->dia->toDateString())
            ->value('ID_periodo');

        // E-501 y E-502 presentes (E-502 corregido en test_02), E-503 ausente: 2 de 3.
        Livewire::test(PanelDiario::class)
            ->set('filters.jornadas', [$this->jornada->ID_jornada])
            ->set('filters.bimestres', [$bimestre])
            ->call('cargar')
            ->assertSee('Prueba M10')
            ->assertSee('66.7 %')
            ->assertSee('Asistencia por semana')
            ->assertSee('Incidencias aprobadas por semana')
            ->assertSee('Estudiantes en alerta')
            ->assertDontSee('No se pudieron cargar las gráficas')
            // Quitar la única jornada la deja marcada de nuevo.
            ->set('filters.jornadas', [])
            ->assertNotified('Deje al menos una jornada seleccionada.')
            ->assertSet('filters.jornadas', [$this->jornada->ID_jornada]);
    }

    public function test_07_un_registro_avisa_al_panel_y_pide_sincronizar(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'clave-de-prueba',
            'queue.default' => 'database',
        ]);
        Event::fake([DatosActualizados::class]);
        Bus::fake([SincronizarNeo4jTiempoReal::class]);

        $idAsistencia = DB::table('Asistencia')->where('ID_estudiante', $this->estudiante('E-501')->ID_estudiante)->value('ID_asistencia');
        app(ProcedimientosService::class)->corregirAsistencia($idAsistencia, '07:01:00', null, 'Prueba de tiempo real');

        Event::assertDispatched(DatosActualizados::class, fn (DatosActualizados $e) => $e->origen === 'mysql');
        Bus::assertDispatched(SincronizarNeo4jTiempoReal::class);

        (new SincronizarNeo4jTiempoReal)->handle(app(SincronizacionNeo4jService::class));
        Event::assertDispatched(DatosActualizados::class, fn (DatosActualizados $e) => $e->origen === 'neo4j');
    }
}
