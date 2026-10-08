<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Models\DocenteGuia;
use App\Models\User;
use App\Services\ProcedimientosService;
use App\Services\UsuarioDocenteService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

/**
 * Criterio de la fase 1: marcar "Es docente guía" crea o reactiva su
 * Docente_guia; desmarcarla lo deja en estado 2 sin tocar sus roles.
 * En SQLite se recrea solo lo mínimo de Docente_guia y v_asignacion_docente
 * (sin triggers); los triggers se prueban contra MySQL.
 */
class UsuarioDocenteServiceTest extends TestCase
{
    use RefreshDatabase;

    private UsuarioDocenteService $servicio;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('Docente_guia')) {
            DB::statement('CREATE TABLE Docente_guia (
                ID_docente INTEGER PRIMARY KEY AUTOINCREMENT,
                Codigo_docente VARCHAR(20) NOT NULL UNIQUE,
                Nombre VARCHAR(50) NOT NULL,
                Apellido VARCHAR(50) NOT NULL,
                Telefono VARCHAR(15) NULL,
                Correo VARCHAR(254) NULL,
                Estado TINYINT NOT NULL DEFAULT 1,
                Fecha_ingreso DATE NULL,
                ID_usuario BIGINT NULL UNIQUE
            )');
            DB::statement("CREATE VIEW v_asignacion_docente AS
                SELECT 0 AS ID_asignacion, 0 AS ID_docente, '' AS Seccion, '' AS Estado_actual,
                       0 AS ID_estado_actual, NULL AS Fecha_inicio WHERE 1 = 0");
        }

        $this->seed(RolesSeeder::class);
        $this->servicio = app(UsuarioDocenteService::class);
    }

    private function datosDocente(array $extra = []): array
    {
        return array_merge([
            'email' => 'Ana.Lopez@Colegio.local',
            'password' => 'secreto123',
            'roles' => [Rol::Secretaria->value],
            'es_docente' => true,
            'docente' => [
                'Nombre' => 'Ana',
                'Apellido' => 'López',
                'Codigo_docente' => 'DOC-001',
                'Telefono' => '5555-0000',
                'Fecha_ingreso' => '2026-01-15',
            ],
        ], $extra);
    }

    public function test_marcar_docente_crea_su_fila_y_arma_el_nombre(): void
    {
        $usuario = $this->servicio->crear($this->datosDocente());

        $this->assertSame('Ana López', $usuario->name);
        $this->assertSame('ana.lopez@colegio.local', $usuario->email);
        $this->assertTrue($usuario->hasRole(Rol::Secretaria->value));
        $this->assertTrue($usuario->esDocenteActivo());
        $this->assertSame('ana.lopez@colegio.local', $usuario->docente->Correo);
        $this->assertTrue($usuario->tieneAcceso());
    }

    public function test_desmarcar_deja_estado_2_sin_tocar_roles_y_remarcar_reactiva_la_misma_fila(): void
    {
        $usuario = $this->servicio->crear($this->datosDocente());
        $idDocente = $usuario->docente->ID_docente;

        $usuario = $this->servicio->actualizar($usuario, $this->datosDocente(['es_docente' => false, 'name' => 'Ana López', 'password' => null]));

        $this->assertSame(2, $usuario->docente->Estado);
        $this->assertTrue($usuario->hasRole(Rol::Secretaria->value));

        $usuario = $this->servicio->actualizar($usuario, $this->datosDocente(['password' => null]));

        $this->assertSame(1, $usuario->docente->Estado);
        $this->assertSame($idDocente, $usuario->docente->ID_docente);
        $this->assertSame(1, DocenteGuia::query()->count());
    }

    public function test_usuario_sin_roles_ni_docente_activo_no_tiene_acceso(): void
    {
        $usuario = $this->servicio->crear($this->datosDocente(['roles' => []]));
        $this->assertTrue($usuario->tieneAcceso());

        $this->servicio->quitarAcceso($usuario);

        $usuario->refresh();
        $this->assertFalse($usuario->tieneAcceso());
        $this->assertSame(2, $usuario->docente->Estado);
    }

    public function test_quien_fue_docente_no_se_elimina(): void
    {
        $usuario = $this->servicio->crear($this->datosDocente());

        $this->expectException(ValidationException::class);
        $this->servicio->eliminar($usuario);
    }

    public function test_usuario_que_nunca_fue_docente_se_elimina(): void
    {
        $usuario = $this->servicio->crear([
            'name' => 'Lector',
            'email' => 'lector@colegio.local',
            'password' => 'secreto123',
            'roles' => [Rol::LectorQr->value],
        ]);

        $this->servicio->eliminar($usuario);

        $this->assertModelMissing($usuario);
    }

    public function test_el_superadmin_conserva_su_rol_y_no_se_elimina(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole(Rol::Superadmin->value);

        $superadmin = $this->servicio->actualizar($superadmin, [
            'name' => $superadmin->name,
            'email' => $superadmin->email,
            'roles' => [Rol::Administrador->value],
        ]);

        $this->assertTrue($superadmin->hasRole(Rol::Superadmin->value));
        $this->assertTrue($superadmin->hasRole(Rol::Administrador->value));

        $this->expectException(ValidationException::class);
        $this->servicio->eliminar($superadmin);
    }

    public function test_los_procedimientos_no_corren_dentro_de_una_transaccion(): void
    {
        $this->expectException(LogicException::class);

        DB::transaction(fn () => app(ProcedimientosService::class)->cerrarAsistenciaPendiente());
    }
}
