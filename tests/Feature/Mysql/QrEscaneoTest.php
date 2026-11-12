<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Filament\Pages\EscanearQr;
use App\Filament\Pages\MisSecciones;
use App\Filament\Pages\PanelDiario;
use App\Filament\Resources\EstudianteResource\Pages\ListEstudiantes;
use App\Filament\Resources\EstudianteResource\Pages\ViewEstudiante;
use App\Filament\Resources\GradoSeccionResource\Pages\ViewGradoSeccion;
use App\Models\AsignacionDocente;
use App\Models\CicloEscolar;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Services\CodigoQrService;
use App\Services\ProcedimientosService;
use App\Services\UsuarioDocenteService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Meta 11 contra MySQL real: escanear el QR registra la asistencia con la
 * hora de la base, la cuenta Lector QR no abre otra página y las hojas de
 * códigos respetan quién ve cada sección.
 *
 * Usa dos jornadas propias, hábiles los 7 días hasta las 23:59: "Prueba
 * M11" empieza dentro de 30 minutos (ahora es Presente) y "Prueba M11
 * tarde" empezó hace dos horas (ahora es Tarde). Por eso no corre de
 * madrugada ni de noche, ni el 1 y 2 de enero.
 */
class QrEscaneoTest extends TestCase
{
    protected User $admin;

    protected int $anio;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL: active MYSQL_PRUEBAS=1 con una base recién cargada.');
        }

        if (now()->hour < 3 || now()->hour >= 22 || now()->dayOfYear < 3) {
            $this->markTestSkipped('Las jornadas de prueba necesitan que sean entre las 03:00 y las 22:00, después del 2 de enero.');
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

        $pri = NivelAcademico::query()->where('Codigo_nivel', 'PRI')->value('ID_nivel');
        $ayer = now()->subDay()->toDateString();

        foreach (['Q' => ['Prueba M11', now()->addMinutes(30)], 'R' => ['Prueba M11 tarde', now()->subHours(2)]] as $letra => [$nombre, $inicio]) {
            $jornada = Jornada::query()->firstOrCreate(['Nombre_jornada' => $nombre], [
                'Hora_inicio' => $inicio->format('H:i:00'),
                'Hora_fin' => '23:59:00',
                'Tolerancia_min' => 30,
                'Anticipacion_min' => 120,
            ]);
            foreach (range(1, 7) as $dia) {
                DB::table('Jornada_dia')->updateOrInsert(['ID_jornada' => $jornada->ID_jornada, 'Dia_semana' => $dia], ['Activo' => 1]);
            }
            if (! DB::table('Periodo_jornada')->where('ID_jornada', $jornada->ID_jornada)->whereNotNull('Fecha_inicio')->exists()) {
                $a = $this->anio;
                $sp->configurarBimestresJornada($a, $jornada->ID_jornada, [
                    1 => ["{$a}-01-02", "{$a}-03-31"],
                    2 => ["{$a}-04-01", "{$a}-06-30"],
                    3 => ["{$a}-07-01", "{$a}-09-30"],
                    4 => ["{$a}-10-01", "{$a}-12-31"],
                ]);
            }
            GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 5, 'Seccion' => $letra, 'ID_jornada' => $jornada->ID_jornada]);
        }

        foreach (['E-401' => ['Q', 'Lía'], 'E-402' => ['R', 'Mario'], 'E-403' => ['Q', 'Nora'], 'E-404' => [null, 'Óscar']] as $codigo => [$letra, $nombre]) {
            $e = Estudiante::query()->firstOrCreate(['Codigo_personal' => $codigo], ['Nombre' => $nombre, 'Apellido' => 'Escaneo']);
            if ($letra && ! DB::table('Historial_estudiante')->where('ID_estudiante', $e->ID_estudiante)->exists()) {
                $sp->inscribirEstudiante($e->ID_estudiante, $this->seccion($letra)->ID_gradoseccion, $ayer);
            }
        }

        if (! User::query()->where('email', 'doc11@colegio.local')->exists()) {
            app(UsuarioDocenteService::class)->crear([
                'email' => 'doc11@colegio.local', 'password' => 'secreto123', 'roles' => [], 'es_docente' => true,
                'docente' => ['Nombre' => 'Rita', 'Apellido' => 'Escaneo', 'Codigo_docente' => 'DOC11'],
            ]);
            $sp->asignarDocente($this->seccion('Q')->ID_gradoseccion, DB::table('Docente_guia')->where('Codigo_docente', 'DOC11')->value('ID_docente'), "{$this->anio}-01-02");
        }
    }

    protected function seccion(string $letra): GradoSeccion
    {
        return GradoSeccion::query()->where(['Anio' => $this->anio, 'Grado' => 5, 'Seccion' => $letra])->firstOrFail();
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

    protected function asistenciaHoy(string $codigo): ?object
    {
        return DB::table('Asistencia as a')->join('Estado_asistencia as ea', 'ea.ID_estado', '=', 'a.ID_estado')
            ->where('a.ID_estudiante', $this->estudiante($codigo)->ID_estudiante)
            ->whereRaw('a.Fecha = fn_hoy()')
            ->first(['a.Hora', 'a.Metodo_registro', 'a.Usuario_registro', 'ea.Nombre_estado']);
    }

    public function test_01_el_lector_solo_abre_la_pantalla_de_escaneo(): void
    {
        $this->como('lector@colegio.local', [Rol::LectorQr]);
        $escanear = EscanearQr::getUrl();

        $this->get($escanear)->assertOk()->assertSee('Esperando lectura');
        foreach (['/admin', '/admin/estudiantes', '/admin/pasar-lista', '/admin/mantenimiento', '/admin/mis-secciones',
            route('filament.admin.qr.seccion', $this->seccion('Q')), route('filament.admin.qr.estudiante', $this->estudiante('E-401'))] as $url) {
            $this->get($url)->assertRedirect($escanear);
        }
        $this->assertFalse(PanelDiario::canAccess());
        $this->post(route('filament.admin.auth.logout'))->assertRedirect();
        $this->assertGuest();

        $this->como('direccion@colegio.local', [Rol::Direccion]);
        $this->get($escanear)->assertForbidden();
        $this->get('/admin')->assertOk();

        $this->como('secre@colegio.local', [Rol::Secretaria]);
        $this->get($escanear)->assertOk();
    }

    public function test_02_escanear_registra_presente_y_avisa_lo_repetido(): void
    {
        $this->como('lector@colegio.local', [Rol::LectorQr]);
        $seccion = DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$this->seccion('Q')->ID_gradoseccion])->t;

        $pagina = Livewire::test(EscanearQr::class)
            ->call('registrar', "  e-401 \n")
            ->assertSet('resultado.tipo', 'exito')
            ->assertSet('resultado.titulo', 'Presente')
            ->assertSet('resultado.nombre', 'Lía Escaneo')
            ->assertSet('resultado.codigo', 'E-401')
            ->assertSet('resultado.seccion', $seccion)
            ->assertDispatched('escaneo', tipo: 'exito')
            ->assertSee('Lía Escaneo')
            ->assertSee($seccion);

        $registro = $this->asistenciaHoy('E-401');
        $this->assertSame(['Presente', 'QR', 'lector@colegio.local'], [$registro->Nombre_estado, $registro->Metodo_registro, $registro->Usuario_registro]);

        // El mismo código otra vez: aviso, sin otro registro.
        $pagina->call('registrar', 'E-401')
            ->assertSet('resultado.tipo', 'aviso')
            ->assertSet('resultado.titulo', 'Ya registrado')
            ->assertSet('resultado.detalle', 'Hoy ya tiene Presente a las '.substr($registro->Hora, 0, 5).'.')
            ->assertDispatched('escaneo', tipo: 'aviso');
        $this->assertSame(1, DB::table('Asistencia')->where('ID_estudiante', $this->estudiante('E-401')->ID_estudiante)->count());

        // Código desconocido, estudiante sin inscripción y lectura vacía.
        $pagina->call('registrar', 'X-999')
            ->assertSet('resultado.tipo', 'error')
            ->assertSet('resultado.titulo', 'Código no encontrado')
            ->assertSet('resultado.nombre', null)
            ->assertDispatched('escaneo', tipo: 'error')
            ->call('registrar', 'E-404')
            ->assertSet('resultado.tipo', 'error')
            ->assertSet('resultado.titulo', 'No se registró')
            ->assertSee('no tiene inscripción vigente')
            ->call('registrar', '   ')
            ->assertSet('resultado.codigo', 'E-404');
        $this->assertNull($this->asistenciaHoy('E-404'));

        $this->assertSame(['E-404', 'X-999', 'E-401', 'E-401'], array_column($pagina->get('recientes'), 'codigo'));
        $pagina->assertSee('Últimas lecturas');
    }

    public function test_03_fuera_de_la_tolerancia_es_tarde(): void
    {
        $this->como('secre@colegio.local', [Rol::Secretaria]);

        Livewire::test(EscanearQr::class)
            ->call('registrar', 'E-402')
            ->assertSet('resultado.tipo', 'tarde')
            ->assertSet('resultado.titulo', 'Tarde')
            ->assertDispatched('escaneo', tipo: 'tarde');

        $registro = $this->asistenciaHoy('E-402');
        $this->assertSame(['Tarde', 'QR', 'secre@colegio.local'], [$registro->Nombre_estado, $registro->Metodo_registro, $registro->Usuario_registro]);
    }

    public function test_04_codigos_imprimibles_por_estudiante_y_por_seccion(): void
    {
        $e401 = $this->estudiante('E-401');
        $q = $this->seccion('Q');
        $r = $this->seccion('R');

        $this->get(route('filament.admin.qr.estudiante', $e401))->assertOk()
            ->assertSee('Código QR de Lía Escaneo')->assertSee('<svg', false)->assertSee('E-401');
        $this->get(route('filament.admin.qr.seccion', $q))->assertOk()
            ->assertSee('2 códigos')->assertSee('E-401')->assertSee('E-403')->assertDontSee('E-402');

        $vacia = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $q->ID_nivel, 'Grado' => 5, 'Seccion' => 'S', 'ID_jornada' => $q->ID_jornada]);
        $this->get(route('filament.admin.qr.seccion', $vacia))->assertOk()->assertSee('no tiene estudiantes activos');

        Livewire::test(ViewEstudiante::class, ['record' => $e401->getKey()])
            ->assertSee('Contenido del código')
            ->assertSee(route('filament.admin.qr.estudiante', $e401));
        Livewire::test(ViewGradoSeccion::class, ['record' => $q->getKey()])
            ->assertActionHasUrl('codigosQr', route('filament.admin.qr.seccion', $q));
        Livewire::test(ListEstudiantes::class)
            ->assertActionHidden('codigosQr')
            ->set('tableFilters.seccion.value', $q->getKey())
            ->assertActionVisible('codigosQr')
            ->assertActionHasUrl('codigosQr', route('filament.admin.qr.seccion', $q));

        // El docente guía imprime solo los de su sección.
        $this->como('doc11@colegio.local', []);
        $this->get(route('filament.admin.qr.seccion', $q))->assertOk()->assertSee('E-401');
        $this->get(route('filament.admin.qr.estudiante', $e401))->assertOk();
        $this->get(route('filament.admin.qr.seccion', $r))->assertForbidden();
        $this->get(route('filament.admin.qr.estudiante', $this->estudiante('E-402')))->assertForbidden();
        $this->get(EscanearQr::getUrl())->assertForbidden();

        $asignacion = AsignacionDocente::query()->where('ID_gradoseccion', $q->getKey())->firstOrFail();
        Livewire::test(MisSecciones::class)
            ->assertTableActionVisible('codigosQr', $asignacion)
            ->assertTableActionHasUrl('codigosQr', route('filament.admin.qr.seccion', $q->getKey()), $asignacion);

        $this->como('secre@colegio.local', [Rol::Secretaria]);
        $this->get(route('filament.admin.qr.seccion', $r))->assertOk()->assertSee('E-402');
    }

    public function test_05_descargar_png_y_zip_por_seccion(): void
    {
        $e401 = $this->estudiante('E-401');
        $q = $this->seccion('Q');

        $png = $this->get(route('filament.admin.qr.estudiante.descargar', $e401))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('filename*=utf-8\'\'L%C3%ADa_Escaneo.png', $png->headers->get('Content-Disposition'));
        $this->assertStringStartsWith("\x89PNG", $png->getContent());

        $zip = $this->get(route('filament.admin.qr.seccion.descargar', $q))->assertOk();
        $texto = DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$q->getKey()])->t;
        $this->assertSame('5to_Primaria_Sección_Q_'.$this->anio, app(CodigoQrService::class)->nombreArchivo($texto));
        $this->assertStringContainsString(rawurlencode('5to_Primaria_Sección_Q_'.$this->anio.'.zip'), $zip->headers->get('Content-Disposition'));

        $archivo = new \ZipArchive;
        $this->assertTrue($archivo->open($zip->baseResponse->getFile()->getPathname()));
        $nombres = [];
        for ($i = 0; $i < $archivo->numFiles; $i++) {
            $nombres[] = $archivo->getNameIndex($i);
            $this->assertStringStartsWith("\x89PNG", $archivo->getFromIndex($i));
        }
        $archivo->close();
        $this->assertEqualsCanonicalizing(['Lía_Escaneo.png', 'Nora_Escaneo.png'], $nombres);

        $vacia = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $q->ID_nivel, 'Grado' => 5, 'Seccion' => 'S', 'ID_jornada' => $q->ID_jornada]);
        $this->get(route('filament.admin.qr.seccion.descargar', $vacia))->assertNotFound();
        $this->get(route('filament.admin.qr.seccion', $q))->assertSee(route('filament.admin.qr.seccion.descargar', $q));

        Livewire::test(ViewGradoSeccion::class, ['record' => $q->getKey()])
            ->assertActionHasUrl('descargarQr', route('filament.admin.qr.seccion.descargar', $q));
        Livewire::test(ViewEstudiante::class, ['record' => $e401->getKey()])
            ->assertSee(route('filament.admin.qr.estudiante.descargar', $e401));

        // El docente guía descarga solo los de su sección.
        $this->como('doc11@colegio.local', []);
        $this->get(route('filament.admin.qr.seccion.descargar', $q))->assertOk();
        $this->get(route('filament.admin.qr.seccion.descargar', $this->seccion('R')))->assertForbidden();
        $this->get(route('filament.admin.qr.estudiante.descargar', $this->estudiante('E-402')))->assertForbidden();
    }
}
