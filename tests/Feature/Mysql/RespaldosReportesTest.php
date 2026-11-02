<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Models\User;
use App\Services\ReportesService;
use App\Services\RespaldoService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/**
 * Respaldos y Reportes contra MySQL real: crear, listar, descargar,
 * restaurar y eliminar un respaldo, y armar los reportes por estudiante,
 * sección, nivel y carrera. Necesita mysqldump y mysql en el PATH (o en
 * RESPALDOS_MYSQLDUMP y RESPALDOS_MYSQL). La restauración vuelve a cargar
 * la misma base que se acaba de respaldar.
 */
class RespaldosReportesTest extends TestCase
{
    protected User $admin;

    protected string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL: active MYSQL_PRUEBAS=1 con una base cargada.');
        }

        $this->carpeta = sys_get_temp_dir().'/respaldos-prueba-'.uniqid();
        config(['respaldos.ruta' => $this->carpeta, 'respaldos.conservar' => 2]);

        $this->admin = User::query()->firstOrCreate(['email' => 'admin@colegio.local'], ['name' => 'Admin', 'password' => 'secreto123']);
        $this->admin->syncRoles([Rol::Administrador->value]);
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->carpeta) && is_dir($this->carpeta)) {
            array_map('unlink', glob($this->carpeta.'/*') ?: []);
            rmdir($this->carpeta);
        }

        parent::tearDown();
    }

    public function test_crear_descargar_restaurar_y_eliminar_respaldo(): void
    {
        $servicio = app(RespaldoService::class);
        $this->assertNotNull($servicio->versionMysqldump(), 'Falta mysqldump.');

        $this->artisan('respaldo:crear')->assertSuccessful();
        $lista = $servicio->lista();
        $this->assertCount(1, $lista);
        $nombre = $lista[0]['nombre'];

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($servicio->ruta($nombre)));
        $sql = (string) $zip->getFromName(RespaldoService::SQL);
        $this->assertStringContainsString('CREATE TABLE `Asistencia`', $sql);
        $this->assertStringContainsString('PROCEDURE `sp_registrar_asistencia`', $sql);
        $this->assertStringContainsString('TRIGGER', $sql);
        $this->assertStringContainsString('EVENT', $sql);
        $this->assertNotFalse($zip->locateName(RespaldoService::MANIFIESTO));
        $zip->close();

        // Página y descarga
        $this->get('/admin/respaldos')->assertOk()->assertSee($nombre);
        $this->get("/admin/respaldos/{$nombre}/descargar")->assertOk()->assertDownload($nombre);
        $this->get('/admin/respaldos/..%2F.env/descargar')->assertNotFound();

        // Restaurar devuelve lo que había al respaldar.
        $estudiantes = DB::table('Estudiante')->count();
        $rutinas = DB::table('information_schema.ROUTINES')->whereRaw('ROUTINE_SCHEMA = DATABASE()')->count();
        $this->artisan('respaldo:restaurar', ['archivo' => $nombre, '--force' => true, '--solo-base' => true, '--sin-copia' => true])->assertSuccessful();
        $this->assertSame($estudiantes, DB::table('Estudiante')->count());
        $this->assertSame($rutinas, DB::table('information_schema.ROUTINES')->whereRaw('ROUTINE_SCHEMA = DATABASE()')->count());

        // Se conservan 2: el tercero borra el más antiguo.
        $this->artisan('respaldo:crear')->assertSuccessful();
        sleep(1);
        $this->artisan('respaldo:crear')->assertSuccessful();
        $this->assertCount(2, $servicio->lista());
        $this->assertNull($servicio->ruta($nombre));

        $servicio->eliminar($servicio->lista()[0]['nombre'], $this->admin->email);
        $this->assertCount(1, $servicio->lista());
    }

    public function test_respaldos_solo_para_administracion(): void
    {
        $direccion = User::query()->firstOrCreate(['email' => 'direccion@colegio.local'], ['name' => 'Dirección', 'password' => 'secreto123']);
        $direccion->syncRoles([Rol::Direccion->value]);
        $this->actingAs($direccion);

        $this->get('/admin/respaldos')->assertForbidden();
        $this->get('/admin/respaldos/respaldo_x.zip/descargar')->assertForbidden();
        $this->get('/admin/reportes')->assertOk();
    }

    public function test_reportes_por_cada_tipo(): void
    {
        $anio = (int) DB::table('Grado_seccion')->max('Anio');
        $servicio = app(ReportesService::class);
        $registros = DB::table('v_asistencia_detalle')->where('Cuenta_en_metricas', 1)->where('Anio', $anio)->count();

        foreach (array_keys(ReportesService::TIPOS) as $tipo) {
            $reporte = $servicio->generar(ReportesService::normalizar(['tipo' => $tipo, 'anio' => $anio, 'contenido' => ['asistencia', 'actitudinal']]), null);
            $this->assertCount(2, $reporte['tablas'], $tipo);

            if ($tipo !== 'CARRERA') {
                // El total de registros es el de la vista, para cualquier agrupación.
                $columna = array_search($tipo === 'ESTUDIANTE' ? 'Días' : 'Registros', array_column($reporte['tablas'][0]['columnas'], 0), true);
                $this->assertSame((string) $registros, $reporte['tablas'][0]['total'][$columna] ?? null, $tipo);
            }
        }

        // Sección elegida: solo sus estudiantes.
        $seccion = (int) DB::table('v_asistencia_detalle')->where('Anio', $anio)->value('ID_gradoseccion');
        $reporte = $servicio->generar(ReportesService::normalizar(['tipo' => 'ESTUDIANTE', 'anio' => $anio, 'secciones' => [$seccion], 'contenido' => ['asistencia']]), null);
        $this->assertCount(1, $reporte['tablas'][0]['grupos']);

        // Un docente solo ve sus secciones.
        $reporte = $servicio->generar(ReportesService::normalizar(['tipo' => 'SECCION', 'anio' => $anio, 'contenido' => ['asistencia']]), []);
        $this->assertSame(0, $reporte['tablas'][0]['filas']);

        $this->get('/admin/reportes/vista?tipo=SECCION&anio='.$anio.'&contenido[]=asistencia')->assertOk()->assertSee('Asistencia por sección');
        $this->get('/admin/reportes/excel?tipo=ESTUDIANTE&anio='.$anio.'&contenido[]=asistencia&contenido[]=actitudinal')
            ->assertOk()->assertDownload('reporte-asistencia-y-actitudinal-por-estudiante-'.now()->format('Y-m-d').'.xlsx');
    }
}
