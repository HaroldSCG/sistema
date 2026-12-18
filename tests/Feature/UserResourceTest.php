<?php

namespace Tests\Feature;

use App\Enums\Permiso;
use App\Enums\Rol;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use App\Services\UsuarioDocenteService;
use App\Support\Alcance;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Tests\TestCase;

class UserResourceTest extends TestCase
{
    use RefreshDatabase;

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

        $superadmin = User::factory()->create();
        $superadmin->assignRole(Rol::Superadmin->value);
        $this->actingAs($superadmin);
    }

    public function test_superadmin_y_administrador_entran_al_modulo(): void
    {
        $this->get('/admin/users')->assertOk();

        $administrador = User::factory()->create();
        $administrador->assignRole(Rol::Administrador->value);
        $this->actingAs($administrador)->get('/admin/users')->assertOk();
        $this->actingAs($administrador)->get('/admin/users/create')->assertForbidden();

        $secretaria = User::factory()->create();
        $secretaria->assignRole(Rol::Secretaria->value);
        $this->actingAs($secretaria)->get('/admin/users')->assertForbidden();
    }

    public function test_permisos_por_rol_suma_y_no_quita_los_de_base(): void
    {
        $direccion = User::factory()->create();
        $direccion->assignRole(Rol::Direccion->value);
        $this->assertFalse(Alcance::puede($direccion, Permiso::Bitacora));

        Livewire::test(ListUsers::class)
            ->assertSee('Permisos por rol')
            ->assertSet('permisos.direccion', fn ($v) => in_array(Permiso::Consulta->value, $v, true))
            // Intenta quitar Consulta (base de Dirección) y sumar Bitácora.
            ->set('permisos.direccion', [Permiso::Bitacora->value])
            ->call('guardarPermisos')
            ->assertHasNoErrors()
            ->assertSet('permisos.direccion', fn ($v) => in_array(Permiso::Consulta->value, $v, true)
                && in_array(Permiso::Bitacora->value, $v, true));

        $direccion = User::query()->find($direccion->id);
        $this->assertTrue(Alcance::puede($direccion, Permiso::Bitacora));
        $this->assertTrue(Alcance::puede($direccion, Permiso::Consulta));
        $this->actingAs($direccion)->get('/admin/bitacora')->assertOk();

        // Se le vuelve a quitar lo sumado.
        $this->actingAs(User::query()->whereHas('roles', fn ($q) => $q->where('name', Rol::Superadmin->value))->first());
        Livewire::test(ListUsers::class)
            ->set('permisos.direccion', [])
            ->call('guardarPermisos');
        $this->assertFalse(Alcance::puede(User::query()->find($direccion->id), Permiso::Bitacora));
        $this->assertTrue(Alcance::puede(User::query()->find($direccion->id), Permiso::Consulta));
    }

    public function test_permisos_del_docente_guia(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'email' => 'rosa@colegio.local',
                'password' => 'secreto123',
                'es_docente' => true,
                'docente.Nombre' => 'Rosa',
                'docente.Apellido' => 'Pérez',
                'docente.Codigo_docente' => 'DOC-060',
            ])
            ->call('create')
            ->assertHasNoFormErrors();
        $docente = User::query()->firstWhere('email', 'rosa@colegio.local');
        $this->assertFalse(Alcance::puede($docente, Permiso::Bitacora));

        Livewire::test(ListUsers::class)
            ->assertSet('permisos.docente', fn ($v) => in_array(Permiso::SusSecciones->value, $v, true)
                && ! in_array(Permiso::Consulta->value, $v, true))
            // Lo del docente no se suma a otros roles.
            ->set('permisos.secretaria', [Permiso::PasarListaSusSecciones->value])
            ->set('permisos.docente', [Permiso::Bitacora->value])
            ->call('guardarPermisos')
            ->assertSet('permisos.secretaria', fn ($v) => ! in_array(Permiso::PasarListaSusSecciones->value, $v, true))
            ->assertSet('permisos.docente', fn ($v) => in_array(Permiso::Bitacora->value, $v, true)
                && in_array(Permiso::SusSecciones->value, $v, true));

        $this->assertTrue(Alcance::puede(User::query()->find($docente->id), Permiso::Bitacora));
        $this->actingAs(User::query()->find($docente->id))->get('/admin/bitacora')->assertOk();

        // Sin docente activo, lo sumado al docente ya no le vale.
        app(UsuarioDocenteService::class)->quitarAcceso($docente);
        Once::flush();
        $this->assertFalse(Alcance::puede(User::query()->find($docente->id), Permiso::Bitacora));
    }

    public function test_solo_superadmin_y_administrador_editan_permisos(): void
    {
        $administrador = User::factory()->create();
        $administrador->assignRole(Rol::Administrador->value);
        $this->actingAs($administrador);
        Livewire::test(ListUsers::class)->assertSee('Permisos por rol')->call('guardarPermisos')->assertOk();

        $this->assertTrue(UserResource::puedeEditarPermisos());

        $direccion = User::factory()->create();
        $direccion->assignRole(Rol::Direccion->value);
        $this->actingAs($direccion);
        $this->assertFalse(UserResource::puedeEditarPermisos());
    }

    public function test_reactivar_acceso_despues_de_quitarlo(): void
    {
        $usuario = User::factory()->create();
        $usuario->assignRole([Rol::Direccion->value, Rol::Secretaria->value]);

        Livewire::test(ListUsers::class)
            ->callTableAction('quitarAcceso', $usuario)
            ->assertTableActionHidden('quitarAcceso', $usuario)
            ->assertTableActionVisible('reactivarAcceso', $usuario);

        $this->assertFalse($usuario->refresh()->tieneAcceso());

        Livewire::test(ListUsers::class)
            ->mountTableAction('reactivarAcceso', $usuario)
            ->assertTableActionDataSet(['roles' => [Rol::Direccion->value, Rol::Secretaria->value]])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $usuario = User::query()->find($usuario->id);
        $this->assertTrue($usuario->tieneAcceso());
        $this->assertTrue($usuario->hasRole(Rol::Direccion->value));
        $this->assertTrue($usuario->hasRole(Rol::Secretaria->value));
    }

    public function test_reactivar_docente_guia(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'email' => 'marta@colegio.local',
                'password' => 'secreto123',
                'es_docente' => true,
                'docente.Nombre' => 'Marta',
                'docente.Apellido' => 'López',
                'docente.Codigo_docente' => 'DOC-050',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $usuario = User::query()->firstWhere('email', 'marta@colegio.local');

        Livewire::test(ListUsers::class)->callTableAction('quitarAcceso', $usuario);
        $this->assertFalse($usuario->refresh()->tieneAcceso());

        Livewire::test(ListUsers::class)
            ->callTableAction('reactivarAcceso', $usuario, ['roles' => [], 'es_docente' => true])
            ->assertHasNoTableActionErrors();

        $usuario = User::query()->find($usuario->id);
        $this->assertTrue($usuario->esDocenteActivo());
        $this->assertSame('DOC-050', $usuario->docente->Codigo_docente);
    }

    public function test_crear_usuario_docente_desde_el_formulario(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'email' => 'pedro@colegio.local',
                'password' => 'secreto123',
                'roles' => [Rol::Administrador->value],
                'es_docente' => true,
                'docente.Nombre' => 'Pedro',
                'docente.Apellido' => 'Ruiz',
                'docente.Codigo_docente' => 'DOC-010',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $usuario = User::query()->firstWhere('email', 'pedro@colegio.local');
        $this->assertSame('Pedro Ruiz', $usuario->name);
        $this->assertTrue($usuario->esDocenteActivo());
        $this->assertTrue($usuario->hasRole(Rol::Administrador->value));
    }

    public function test_lector_qr_no_se_combina(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Kiosco',
                'email' => 'kiosco@colegio.local',
                'password' => 'secreto123',
                'roles' => [Rol::LectorQr->value, Rol::Secretaria->value],
            ])
            ->call('create')
            ->assertHasFormErrors(['roles']);
    }

    public function test_editar_docente_conserva_su_codigo_y_no_toma_el_de_otro(): void
    {
        foreach (['ana' => 'DOC-030', 'beto' => 'DOC-031'] as $nombre => $codigo) {
            Livewire::test(CreateUser::class)
                ->fillForm([
                    'email' => "{$nombre}@colegio.local",
                    'password' => 'secreto123',
                    'es_docente' => true,
                    'docente.Nombre' => ucfirst($nombre),
                    'docente.Apellido' => 'Docente',
                    'docente.Codigo_docente' => $codigo,
                ])
                ->call('create')
                ->assertHasNoFormErrors();
        }

        $ana = User::query()->firstWhere('email', 'ana@colegio.local');

        // Guardar sin cambiar el código: antes fallaba con "Unknown column users.id".
        Livewire::test(EditUser::class, ['record' => $ana->getKey()])
            ->fillForm(['docente.Telefono' => '5555-0000'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('5555-0000', $ana->refresh()->docente->Telefono);

        Livewire::test(EditUser::class, ['record' => $ana->getKey()])
            ->fillForm(['docente.Codigo_docente' => 'DOC-031'])
            ->call('save')
            ->assertHasFormErrors(['docente.Codigo_docente' => 'unique']);

        Livewire::test(EditUser::class, ['record' => $ana->getKey()])
            ->fillForm(['email' => 'beto@colegio.local'])
            ->call('save')
            ->assertHasFormErrors(['email' => 'unique']);
    }

    public function test_editar_y_desmarcar_docente(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'email' => 'luisa@colegio.local',
                'password' => 'secreto123',
                'es_docente' => true,
                'docente.Nombre' => 'Luisa',
                'docente.Apellido' => 'Mejía',
                'docente.Codigo_docente' => 'DOC-020',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $usuario = User::query()->firstWhere('email', 'luisa@colegio.local');

        Livewire::test(EditUser::class, ['record' => $usuario->getKey()])
            ->assertFormSet(['es_docente' => true, 'docente.Codigo_docente' => 'DOC-020'])
            ->fillForm(['es_docente' => false, 'name' => 'Luisa Mejía'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(2, $usuario->refresh()->docente->Estado);
        $this->assertFalse($usuario->tieneAcceso());

        Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$usuario]);
    }
}
