<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Exports\RegistroAsistenciaExport;
use App\Filament\Pages\CierresAsistencia;
use App\Filament\Pages\PasarLista;
use App\Filament\Pages\RegistroAsistencia;
use App\Models\CicloEscolar;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\HistorialEstudiante;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Models\Vistas\AsistenciaDetalle;
use App\Services\ProcedimientosService;
use App\Services\UsuarioDocenteService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Meta 5 de punta a punta contra MySQL real: pasar lista, corregir,
 * registro, cierres y panel diario. Mismas condiciones que las otras
 * pruebas de esta carpeta (MYSQL_PRUEBAS=1, base recién cargada).
 *
 * Usa su propia jornada "Prueba M5", hábil los 7 días, que abre dos horas
 * antes de la hora actual y termina a las 23:59: así hoy siempre está en
 * registro y el evento de cierre no la toca mientras corre la prueba. Por
 * eso no corre de madrugada ni de noche, ni el 1 y 2 de enero.
 */
class OperacionDiariaTest extends TestCase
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

        if (now()->hour < 3 || now()->hour >= 22 || now()->dayOfYear < 3) {
            $this->markTestSkipped('La jornada de prueba necesita que sean entre las 03:00 y las 22:00, después del 2 de enero.');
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

        $this->jornada = Jornada::query()->updateOrCreate(['Nombre_jornada' => 'Prueba M5'], [
            'Hora_inicio' => now()->subHours(2)->format('H:00:00'),
            'Hora_fin' => '23:59:00',
            'Tolerancia_min' => 30,
            'Anticipacion_min' => 60,
        ]);
        foreach (range(1, 7) as $dia) {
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
        $z = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 4, 'Seccion' => 'Z', 'ID_jornada' => $this->jornada->ID_jornada]);
        $w = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 4, 'Seccion' => 'W', 'ID_jornada' => $this->jornada->ID_jornada]);

        $ayer = now()->subDay()->toDateString();
        foreach (['E-201' => [$z, 'Gabi'], 'E-202' => [$z, 'Hugo'], 'E-203' => [$z, 'Inés'], 'E-204' => [$w, 'Juan']] as $codigo => [$seccion, $nombre]) {
            $e = Estudiante::query()->firstOrCreate(['Codigo_personal' => $codigo], ['Nombre' => $nombre, 'Apellido' => 'Asistencia']);
            if (! DB::table('Historial_estudiante')->where('ID_estudiante', $e->ID_estudiante)->exists()) {
                $sp->inscribirEstudiante($e->ID_estudiante, $seccion->ID_gradoseccion, $ayer);
            }
        }

        if (! User::query()->where('email', 'doc5@colegio.local')->exists()) {
            app(UsuarioDocenteService::class)->crear([
                'email' => 'doc5@colegio.local', 'password' => 'secreto123', 'roles' => [], 'es_docente' => true,
                'docente' => ['Nombre' => 'Olga', 'Apellido' => 'Asistencia', 'Codigo_docente' => 'DOC5'],
            ]);
            $sp->asignarDocente($z->ID_gradoseccion, DB::table('Docente_guia')->where('Codigo_docente', 'DOC5')->value('ID_docente'), "{$this->anio}-01-02");
        }
    }

    protected function seccion(string $letra): GradoSeccion
    {
        return GradoSeccion::query()->where(['Anio' => $this->anio, 'Grado' => 4, 'Seccion' => $letra])->firstOrFail();
    }

    protected function fila(string $codigo): HistorialEstudiante
    {
        return HistorialEstudiante::query()->where('Codigo_personal', $codigo)->latest('ID_historial')->firstOrFail();
    }

    protected function asistenciaHoy(string $codigo): ?object
    {
        return DB::table('Asistencia as a')->join('Estudiante as e', 'e.ID_estudiante', '=', 'a.ID_estudiante')
            ->where('e.Codigo_personal', $codigo)->where('a.Fecha', now()->toDateString())->select('a.*')->first();
    }

    /** Hora relativa al inicio de la jornada de prueba. */
    protected function hora(int $minutos): string
    {
        return now()->setTimeFromTimeString($this->jornada->Hora_inicio)->addMinutes($minutos)->format('H:i');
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
        foreach (['', 'pasar-lista', "pasar-lista?seccion={$this->seccion('Z')->getKey()}", 'registro-asistencia', 'cierres'] as $ruta) {
            $this->get("/admin/{$ruta}")->assertOk();
        }

        // Dirección revisa Pasar lista de todas las secciones, sin editar.
        $this->como('direccion@colegio.local', [Rol::Direccion]);
        $this->get('/admin')->assertOk();
        $this->get('/admin/registro-asistencia')->assertOk();
        $this->get("/admin/pasar-lista?seccion={$this->seccion('Z')->getKey()}")->assertOk()->assertSee('Solo lectura')->assertDontSee('data-accion="', false);
        $this->get('/admin/cierres')->assertForbidden();

        $this->como('secre@colegio.local', [Rol::Secretaria]);
        $this->get('/admin/pasar-lista')->assertOk();
        $this->get('/admin/cierres')->assertForbidden();
    }

    public function test_02_pasar_lista(): void
    {
        $z = $this->seccion('Z');
        $hoy = now()->toDateString();
        $pagina = Livewire::test(PasarLista::class)->set('seccion', $z->getKey());

        // Una fila por inscrito de la sección y una columna por día lectivo del año.
        $matriz = $pagina->instance()->matriz();
        $filas = collect($matriz['filas'])->keyBy('codigo');
        $this->assertEqualsCanonicalizing(['E-201', 'E-202', 'E-203'], $filas->keys()->all());
        $this->assertContains($hoy, array_column($matriz['fechas'], 'fecha'));
        $this->assertSame('sin_registro', $filas['E-201']['celdas'][$hoy]['clave']);
        // Antes de inscribirse (ayer) no estaba en la sección; mañana es un día por venir.
        $this->assertSame('fuera', $filas['E-201']['celdas'][now()->subDays(2)->toDateString()]['clave'] ?? 'fuera');
        $this->assertSame('futuro', $filas['E-201']['celdas'][now()->addDay()->toDateString()]['clave']);
        $pagina->assertSee('Presente hasta las '.$this->hora(30))
            ->assertSee('data-accion="marcar"', false)
            ->assertSee('data-accion="marcarDia"', false);

        $pagina->callAction('marcar', data: ['hora' => $this->hora(10)], arguments: ['estudiante' => $this->fila('E-201')->ID_estudiante, 'fecha' => $hoy])
            ->assertHasNoActionErrors()
            ->assertNotified('Gabi Asistencia: Presente');
        $this->assertSame(1, (int) $this->asistenciaHoy('E-201')->ID_estado);
        $this->assertSame('Manual', $this->asistenciaHoy('E-201')->Metodo_registro);

        // El encabezado del día marca a los que faltan, con la misma hora.
        $pagina = Livewire::test(PasarLista::class)
            ->set('seccion', $z->getKey())
            ->callAction('marcarDia', data: ['hora' => $this->hora(60)], arguments: ['fecha' => $hoy])
            ->assertNotified('2 llegadas registradas (2 Tarde)');
        $this->assertSame(2, (int) $this->asistenciaHoy('E-202')->ID_estado);

        $filas = collect($pagina->instance()->matriz()['filas'])->keyBy('codigo');
        $this->assertSame(['presente', 'tarde'], [$filas['E-201']['celdas'][$hoy]['clave'], $filas['E-202']['celdas'][$hoy]['clave']]);
        $this->assertTrue($filas['E-201']['celdas'][$hoy]['editable']);
        $this->assertSame(['presente' => 1, 'tarde' => 0, 'ausente' => 0, 'porcentaje' => 100.0],
            array_intersect_key($filas['E-201']['totales'], array_flip(['presente', 'tarde', 'ausente', 'porcentaje'])));

        // Las columnas de totales se despliegan con el botón del final.
        $pagina->assertDontSee('title="Presentes"', false)
            ->call('alternarTotales')
            ->assertSee('title="Presentes"', false);

        // Un día futuro no se marca por aquí, ni un estudiante de otra sección.
        Livewire::test(PasarLista::class)->set('seccion', $z->getKey())
            ->callAction('marcar', data: ['hora' => $this->hora(10)], arguments: ['estudiante' => $this->fila('E-203')->ID_estudiante, 'fecha' => now()->addDay()->toDateString()])
            ->assertStatus(422);
        Livewire::test(PasarLista::class)->set('seccion', $z->getKey())
            ->callAction('marcar', data: ['hora' => $this->hora(10)], arguments: ['estudiante' => $this->fila('E-204')->ID_estudiante, 'fecha' => $hoy])
            ->assertStatus(422);
        $this->assertNull($this->asistenciaHoy('E-204'));
    }

    public function test_03_corregir(): void
    {
        $z = $this->seccion('Z');
        Livewire::test(PasarLista::class)
            ->set('seccion', $z->getKey())
            ->callAction('corregir', data: ['hora' => null, 'motivo' => 'Se retiró antes de clase'], arguments: ['asistencia' => $this->asistenciaHoy('E-201')->ID_asistencia])
            ->assertHasNoActionErrors()
            ->assertNotified('Asistencia corregida: Ausente');
        $a = $this->asistenciaHoy('E-201');
        $this->assertSame([3, 'admin@colegio.local'], [(int) $a->ID_estado, $a->Usuario_correccion]);

        // Fuera del horario: la base lo rechaza con su mensaje.
        Livewire::test(PasarLista::class)
            ->set('seccion', $z->getKey())
            ->callAction('corregir', data: ['hora' => '23:59', 'motivo' => 'Prueba'], arguments: ['asistencia' => $this->asistenciaHoy('E-202')->ID_asistencia])
            ->assertNotified('No se pudo completar la operación');
        $this->assertSame(2, (int) $this->asistenciaHoy('E-202')->ID_estado);

        // Solo días lectivos: el 1 de enero (antes del bimestre 1) no es una columna.
        $fechas = array_column(Livewire::test(PasarLista::class)->set('seccion', $z->getKey())->instance()->matriz()['fechas'], 'fecha');
        $this->assertNotContains("{$this->anio}-01-01", $fechas);
        $this->assertContains("{$this->anio}-01-02", $fechas);

        // Por bimestre: solo los días de ese bimestre.
        $b4 = Livewire::test(PasarLista::class)->set('seccion', $z->getKey())->set('bimestre', 4)->instance()->matriz()['fechas'];
        $this->assertSame([4], array_values(array_unique(array_column($b4, 'bimestre'))));
    }

    public function test_04_registro_y_alcance_del_docente(): void
    {
        $z = $this->seccion('Z');
        $deZ = AsistenciaDetalle::query()->where('ID_gradoseccion', $z->getKey())->where('Fecha', now()->toDateString())->get();
        $this->assertCount(3, $deZ);

        Livewire::test(RegistroAsistencia::class)
            ->filterTable('seccion', $z->getKey())
            ->assertCanSeeTableRecords($deZ)
            ->filterTable('corregida', true)
            ->assertCanSeeTableRecords($deZ->where('Codigo_personal', 'E-201'))
            ->assertCanNotSeeTableRecords($deZ->where('Codigo_personal', 'E-202'));
        Livewire::test(RegistroAsistencia::class)
            ->filterTable('estado', 2)
            ->assertCanSeeTableRecords($deZ->whereIn('Codigo_personal', ['E-202', 'E-203']))
            ->assertCanNotSeeTableRecords($deZ->where('Codigo_personal', 'E-201'));

        // Exporta lo filtrado, con la misma consulta que la tabla.
        $pagina = Livewire::test(RegistroAsistencia::class)->filterTable('seccion', $z->getKey());
        $this->assertSame(3, $pagina->instance()->getFilteredSortedTableQuery()->count());
        $archivo = app(RegistroAsistenciaExport::class)->descargar($pagina->instance()->getFilteredSortedTableQuery())->getFile();
        $this->assertGreaterThan(0, $archivo->getSize());
        $lector = new Reader;
        $lector->open($archivo->getPathname());
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
        }
        $lector->close();
        $this->assertCount(4, $filas);
        $this->assertSame('Código', $filas[0][2]);
        $this->assertEqualsCanonicalizing(['E-201', 'E-202', 'E-203'], array_column(array_slice($filas, 1), 2));
        // El texto de la sección lo arma el modelo, no la consulta.
        $this->assertStringContainsString('Sección Z', $filas[1][4]);
        $pagina->callAction('exportar')->assertFileDownloaded();

        $this->flushSession();
        $this->actingAs(User::query()->where('email', 'doc5@colegio.local')->firstOrFail());
        // El docente guía revisa solo su sección (se abre sola) y sin editar.
        $this->get('/admin/pasar-lista')->assertOk()->assertSee('Solo lectura')->assertDontSee('data-accion="', false);
        $lista = Livewire::test(PasarLista::class);
        $this->assertSame([$z->getKey()], array_keys($lista->instance()->secciones()));
        $this->assertSame($z->getKey(), $lista->get('seccion'));
        $this->assertFalse($lista->instance()->puedeEditar());
        $lista->assertActionHidden('marcar')->assertActionHidden('corregir')->assertActionHidden('marcarDia');
        // Otra sección por la URL no se abre.
        $this->assertSame($z->getKey(), Livewire::withQueryParams(['seccion' => $this->seccion('W')->getKey()])->test(PasarLista::class)->get('seccion'));
        $otra = AsistenciaDetalle::query()->where('ID_gradoseccion', '<>', $z->getKey())->first();
        Livewire::test(RegistroAsistencia::class)
            ->assertCanSeeTableRecords($deZ)
            ->assertCanNotSeeTableRecords(array_filter([$otra]))
            ->assertTableActionHidden('corregir', $deZ->first());
        $this->get('/admin')->assertOk()->assertSee('Prueba M5')->assertDontSee('Matutina');
    }

    public function test_05_panel_diario(): void
    {
        $this->get('/admin')
            ->assertOk()
            ->assertSee('Prueba M5')
            ->assertSee('En registro')
            ->assertSee('Secciones sin captura')
            ->assertSee(DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$this->seccion('W')->getKey()])->t);
    }

    public function test_06_cierres(): void
    {
        $id = $this->jornada->ID_jornada;
        $hoy = now()->toDateString();
        $ayer = now()->subDay()->toDateString();

        Livewire::test(CierresAsistencia::class)
            ->callAction('cerrar', data: ['jornada' => $id, 'fecha' => $hoy])
            ->assertNotified('No se pudo completar la operación');
        $this->assertFalse(DB::table('Cierre_asistencia')->where(['ID_jornada' => $id, 'Fecha' => $hoy])->exists());

        Livewire::test(CierresAsistencia::class)
            ->callAction('cerrar', data: ['jornada' => $id, 'fecha' => $ayer])
            ->assertHasNoActionErrors()
            ->assertNotified('Día cerrado');
        $this->assertTrue(DB::table('Cierre_asistencia')->where(['ID_jornada' => $id, 'Fecha' => $ayer])->exists());

        // Ayer, cerrado y lectivo, ya cuenta en las métricas.
        $this->assertGreaterThan(0, (int) DB::table('v_metricas_asistencia_estudiante')
            ->where('Codigo_personal', 'E-201')->where('Anio', $this->anio)->sum('Dias_obligatorios'));

        Livewire::test(CierresAsistencia::class)
            ->callAction('pendiente')
            ->assertNotified();
    }

    public function test_07_v_asistencia_detalle_se_fusiona_con_la_consulta(): void
    {
        // Con una subconsulta en el SELECT MySQL materializaba toda Asistencia
        // (tabla derivada) antes de filtrar: el Registro tardaba segundos.
        $plan = DB::select('EXPLAIN SELECT * FROM v_asistencia_detalle WHERE ID_estudiante = 1');

        $this->assertSame([], array_values(array_filter($plan, fn ($fila) => $fila->select_type === 'DERIVED' || str_starts_with((string) $fila->table, '<derived'))));
    }
}
