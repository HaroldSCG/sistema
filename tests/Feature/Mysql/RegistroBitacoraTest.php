<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Enums\TipoBitacora;
use App\Filament\Pages\Bitacora;
use App\Filament\Pages\EscanearQr;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Models\CicloEscolar;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\MovimientoBitacora;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Services\ProcedimientosService;
use App\Services\UsuarioDocenteService;
use App\Support\Bitacora as Anotador;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Administración > Bitácora contra MySQL real: qué deja cada operación en
 * los tres apartados y la página con sus filtros. Mismas condiciones que
 * las otras pruebas de esta carpeta (MYSQL_PRUEBAS=1, base recién
 * cargada); usa su propia jornada "Prueba bitácora". Corre después de
 * CalendarioEstructuraTest, que espera crear el año él mismo.
 */
class RegistroBitacoraTest extends TestCase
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

        $this->jornada = Jornada::query()->firstOrCreate(['Nombre_jornada' => 'Prueba bitácora'], [
            'Hora_inicio' => '07:00:00', 'Hora_fin' => '12:00:00', 'Tolerancia_min' => 10, 'Anticipacion_min' => 60,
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
        foreach (['P', 'Q'] as $letra) {
            GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 4, 'Seccion' => $letra, 'ID_jornada' => $this->jornada->ID_jornada]);
        }

        CategoriaIncidenciaActitudinal::query()->firstOrCreate(
            ['Nombre_categoria' => 'Prueba bitácora'],
            ['Nivel_severidad' => 'MENOR', 'Puntos_min' => 0.50, 'Puntos_max' => 0.50],
        );
    }

    protected function seccion(string $letra): GradoSeccion
    {
        return GradoSeccion::query()->where(['Anio' => $this->anio, 'Grado' => 4, 'Seccion' => $letra, 'ID_jornada' => $this->jornada->ID_jornada])->firstOrFail();
    }

    protected function ultimo(TipoBitacora $tipo): MovimientoBitacora
    {
        return MovimientoBitacora::query()->where('tipo', $tipo->value)->latest('id')->firstOrFail();
    }

    protected function como(string $email, array $roles): void
    {
        $usuario = User::query()->firstOrCreate(['email' => $email], ['name' => $email, 'password' => 'secreto123']);
        $usuario->syncRoles(array_map(fn (Rol $r) => $r->value, $roles));
        $this->flushSession();
        $this->actingAs($usuario);
    }

    public function test_01_solo_administracion_ve_la_bitacora(): void
    {
        $this->get('/admin/bitacora')->assertOk()->assertSee('Administración y docentes')->assertSee('Estudiantes')->assertSee('Sistema');

        $this->como('direccion@colegio.local', [Rol::Direccion]);
        $this->get('/admin/bitacora')->assertForbidden();

        $this->como('secre@colegio.local', [Rol::Secretaria]);
        $this->get('/admin/bitacora')->assertForbidden();
    }

    public function test_02_usuarios_docentes_e_incidencias(): void
    {
        $usuarios = app(UsuarioDocenteService::class);
        $sp = app(ProcedimientosService::class);

        $docente = User::query()->where('email', 'docbit@colegio.local')->first()
            ?? $usuarios->crear([
                'email' => 'docbit@colegio.local', 'password' => 'secreto123', 'roles' => [], 'es_docente' => true,
                'docente' => ['Nombre' => 'Rita', 'Apellido' => 'Bitácora', 'Codigo_docente' => 'DOCBIT'],
            ]);
        $creado = $this->ultimo(TipoBitacora::UsuarioCreado);
        $this->assertSame('administracion', $creado->apartado);
        $this->assertStringContainsString('docbit@colegio.local', $creado->descripcion);
        $this->assertStringContainsString('Docente guía: Sí', $creado->comentario);
        $this->assertSame('admin@colegio.local', $creado->usuario);

        $usuarios->actualizar($docente, [
            'email' => 'docbit@colegio.local', 'roles' => [Rol::Secretaria->value], 'es_docente' => true,
            'docente' => ['Nombre' => 'Rita', 'Apellido' => 'Bitácora', 'Codigo_docente' => 'DOCBIT', 'Telefono' => '5555-1234'],
        ]);
        $editado = $this->ultimo(TipoBitacora::UsuarioEditado);
        $this->assertStringContainsString('Roles: (vacío) → Secretaría', $editado->comentario);
        $this->assertStringContainsString('Teléfono: (vacío) → 5555-1234', $editado->comentario);

        $idDocente = (int) DB::table('Docente_guia')->where('Codigo_docente', 'DOCBIT')->value('ID_docente');
        $p = $this->seccion('P');
        if (! DB::table('Asignacion_docente')->where('ID_docente', $idDocente)->where('ID_gradoseccion', $p->ID_gradoseccion)->exists()) {
            $sp->asignarDocente($p->ID_gradoseccion, $idDocente, "{$this->anio}-01-02");
            $asignado = $this->ultimo(TipoBitacora::DocenteAsignado);
            $this->assertStringContainsString('Rita Bitácora quedó como docente guía de', $asignado->descripcion);
            $this->assertStringContainsString('Sección:', $asignado->comentario);
        }

        // El docente pide una incidencia y administración la aprueba.
        $estudiante = Estudiante::query()->firstOrCreate(['Codigo_personal' => 'E-BIT1'], ['Nombre' => 'Tomás', 'Apellido' => 'Bitácora']);
        if (! DB::table('Historial_estudiante')->where('ID_estudiante', $estudiante->ID_estudiante)->exists()) {
            $sp->inscribirEstudiante($estudiante->ID_estudiante, $p->ID_gradoseccion, now()->toDateString());
        }
        $categoria = CategoriaIncidenciaActitudinal::query()->where('Nombre_categoria', 'Prueba bitácora')->firstOrFail();

        $this->flushSession();
        $this->actingAs($docente->refresh());
        $id = (int) $sp->solicitarIncidenciaActitudinal($estudiante->ID_estudiante, $categoria->ID_categoria, '0.50', now()->toDateString(), 'Habló en clase')[0]['ID_solicitud'];
        $solicitada = $this->ultimo(TipoBitacora::IncidenciaSolicitada);
        $this->assertSame('docbit@colegio.local', $solicitada->usuario);
        $this->assertStringContainsString('Tomás Bitácora (E-BIT1)', $solicitada->descripcion);
        $this->assertStringContainsString('Descripción: Habló en clase', $solicitada->comentario);
        $this->assertStringContainsString('Puntos: −0.50', $solicitada->comentario);

        $this->flushSession();
        $this->actingAs($this->admin);
        $sp->resolverIncidenciaActitudinal($id, true, 'De acuerdo');
        $aprobada = $this->ultimo(TipoBitacora::IncidenciaAprobada);
        $this->assertStringContainsString('Solicitó: docbit@colegio.local', $aprobada->comentario);
        $this->assertStringContainsString('Comentario de la resolución: De acuerdo', $aprobada->comentario);

        $actitudinal = $this->ultimo(TipoBitacora::Actitudinal);
        $this->assertSame('estudiantes', $actitudinal->apartado);
        $this->assertMatchesRegularExpression('/\d+\.\d{2} → \d+\.\d{2} \(−0\.50\)/u', $actitudinal->descripcion);
        $this->assertSame($estudiante->ID_estudiante, $actitudinal->datos['ID_estudiante']);

        // Quitarle el acceso es desactivarlo.
        $usuarios->quitarAcceso($docente->refresh());
        $desactivado = $this->ultimo(TipoBitacora::UsuarioDesactivado);
        $this->assertStringContainsString('Era docente guía: Sí', $desactivado->comentario);
        $this->assertStringContainsString('Roles que tenía: Secretaría', $desactivado->comentario);
    }

    public function test_03_estudiantes(): void
    {
        $sp = app(ProcedimientosService::class);
        Estudiante::query()->where('Codigo_personal', 'E-BIT2')->whereDoesntHave('historial')->delete();

        $estudiante = Estudiante::query()->where('Codigo_personal', 'E-BIT2')->first()
            ?? Estudiante::query()->create(['Codigo_personal' => 'E-BIT2', 'Nombre' => 'Ana', 'Apellido' => 'Bitácora']);
        $this->assertStringContainsString('E-BIT2', $this->ultimo(TipoBitacora::EstudianteCreado)->descripcion);

        $estudiante->update(['Nombre' => $estudiante->Nombre === 'Ana' ? 'Ana María' : 'Ana']);
        $this->assertMatchesRegularExpression('/Nombre: Ana( María)? → Ana( María)?/u', $this->ultimo(TipoBitacora::EstudianteEditado)->comentario);

        if (! DB::table('Historial_estudiante')->where('ID_estudiante', $estudiante->ID_estudiante)->whereNull('Fecha_fin')->exists()) {
            $sp->inscribirEstudiante($estudiante->ID_estudiante, $this->seccion('P')->ID_gradoseccion, now()->subDays(10)->toDateString(), 'Viene de otro colegio');
            $inscrito = $this->ultimo(TipoBitacora::Inscripcion);
            $this->assertStringContainsString('Observación: Viene de otro colegio', $inscrito->comentario);
        }

        $actual = DB::table('Historial_estudiante')->where('ID_estudiante', $estudiante->ID_estudiante)->whereNull('Fecha_fin')->value('ID_gradoseccion');
        $destino = (int) $actual === $this->seccion('P')->ID_gradoseccion ? $this->seccion('Q') : $this->seccion('P');
        $sp->trasladarEstudiante($estudiante->ID_estudiante, $destino->ID_gradoseccion, now()->toDateString(), 'Cambio pedido por la familia');
        $traslado = $this->ultimo(TipoBitacora::Traslado);
        $this->assertSame('estudiantes', $traslado->apartado);
        $this->assertStringContainsString('Sección anterior:', $traslado->comentario);
        $this->assertStringContainsString('Motivo: Cambio pedido por la familia', $traslado->comentario);

        // Con inscripción abierta la base no deja desactivarlo: no queda nada en la bitácora.
        $antes = MovimientoBitacora::query()->where('tipo', TipoBitacora::EstudianteEstado->value)->count();
        try {
            $estudiante->update(['Estado' => 2]);
        } catch (QueryException) {
        }
        $this->assertSame($antes, MovimientoBitacora::query()->where('tipo', TipoBitacora::EstudianteEstado->value)->count());

        $suelto = Estudiante::query()->firstOrCreate(['Codigo_personal' => 'E-BIT3'], ['Nombre' => 'Eva', 'Apellido' => 'Bitácora']);
        $suelto->update(['Estado' => 2]);
        $this->assertStringContainsString('Activo → Inactivo', $this->ultimo(TipoBitacora::EstudianteEstado)->comentario);
        $suelto->update(['Estado' => 1]);
    }

    public function test_04_sistema(): void
    {
        // Un código que no es de nadie en la pantalla de escaneo.
        Livewire::test(EscanearQr::class)->call('registrar', 'NO-EXISTE-123');
        $qr = $this->ultimo(TipoBitacora::QrNoReconocido);
        $this->assertSame('sistema', $qr->apartado);
        $this->assertStringContainsString('NO-EXISTE-123', $qr->comentario);

        // Un procedimiento que la base rechaza.
        $estudiante = Estudiante::query()->firstOrCreate(['Codigo_personal' => 'E-BIT1'], ['Nombre' => 'Tomás', 'Apellido' => 'Bitácora']);
        try {
            app(ProcedimientosService::class)->inscribirEstudiante($estudiante->ID_estudiante, $this->seccion('Q')->ID_gradoseccion, '1990-01-01');
        } catch (RuntimeException) {
        }
        $rechazo = $this->ultimo(TipoBitacora::OperacionRechazada);
        $this->assertStringContainsString('No se pudo inscribir a un estudiante', $rechazo->descripcion);
        $this->assertStringContainsString('Tomás Bitácora (E-BIT1)', $rechazo->comentario);

        // Un error que llega al manejador de Laravel, una vez cada 10 minutos.
        $mensaje = 'Error de prueba '.uniqid();
        foreach ([1, 2] as $vez) {
            report(new RuntimeException($mensaje));
        }
        $this->assertSame(1, MovimientoBitacora::query()->where('tipo', TipoBitacora::ErrorAplicacion->value)->where('descripcion', $mensaje)->count());
        $error = $this->ultimo(TipoBitacora::ErrorAplicacion);
        $this->assertSame('error', $error->nivel);
        $this->assertStringContainsString('Lugar: tests/Feature/Mysql/RegistroBitacoraTest.php', $error->comentario);

        // Lo que el navegador muestra en la consola.
        $this->postJson('/admin/bitacora/navegador', [
            'tipo' => 'error', 'mensaje' => 'TypeError: x is undefined '.uniqid(), 'origen' => url('/admin').':10:5', 'pagina' => url('/admin'),
        ])->assertNoContent();
        $this->assertStringContainsString('TypeError: x is undefined', $this->ultimo(TipoBitacora::ErrorNavegador)->descripcion);

        // Un intento de entrar con la contraseña equivocada.
        event(new Failed('web', $this->admin, ['email' => 'admin@colegio.local', 'password' => 'mala']));
        $this->assertStringContainsString('Contraseña incorrecta', $this->ultimo(TipoBitacora::AccesoFallido)->comentario);

        // Sin MySQL la fila espera en un archivo y pasa a la tabla después.
        $pendientes = storage_path(Anotador::PENDIENTES);
        file_put_contents($pendientes, json_encode([
            'fecha' => now()->subMinute()->format('Y-m-d H:i:s'), 'apartado' => 'sistema', 'tipo' => TipoBitacora::ErrorBaseDatos->value,
            'nivel' => 'error', 'descripcion' => 'Falla de la base de datos: prueba pendiente', 'comentario' => null, 'datos' => null,
            'usuario' => 'Sistema', 'ip' => null,
        ]).PHP_EOL, FILE_APPEND);
        Anotador::recuperarPendientes();
        $this->assertFileDoesNotExist($pendientes);
        $this->assertTrue(MovimientoBitacora::query()->where('descripcion', 'Falla de la base de datos: prueba pendiente')->exists());
    }

    public function test_05_la_pagina_separa_los_apartados_y_filtra(): void
    {
        $traslado = $this->ultimo(TipoBitacora::Traslado);
        $creado = $this->ultimo(TipoBitacora::UsuarioCreado);
        $qr = $this->ultimo(TipoBitacora::QrNoReconocido);

        Livewire::test(Bitacora::class)
            ->assertSet('activeTab', 'administracion')
            ->call('loadTable')
            ->assertCanSeeTableRecords([$creado])
            ->assertCanNotSeeTableRecords([$traslado, $qr])
            ->set('activeTab', 'estudiantes')
            ->assertCanSeeTableRecords([$traslado])
            ->assertCanNotSeeTableRecords([$creado])
            ->filterTable('tipo', [TipoBitacora::Inscripcion->value])
            ->assertCanNotSeeTableRecords([$traslado])
            ->set('activeTab', 'sistema')
            ->assertCanSeeTableRecords([$qr])
            ->filterTable('fechas', ['desde' => now()->addDay()->toDateString()])
            ->assertCanNotSeeTableRecords([$qr]);

        Livewire::test(Bitacora::class, ['activeTab' => 'estudiantes'])
            ->call('loadTable')
            ->mountTableAction('ver', $traslado)
            ->assertMountedActionModalSee(['Motivo: Cambio pedido por la familia', 'Abrir la ficha del estudiante']);
    }
}
