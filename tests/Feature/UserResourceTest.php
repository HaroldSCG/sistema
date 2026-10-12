<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    public function test_solo_el_superadmin_entra_al_modulo(): void
    {
        $this->get('/admin/users')->assertOk();

        $secretaria = User::factory()->create();
        $secretaria->assignRole(Rol::Secretaria->value);
        $this->actingAs($secretaria)->get('/admin/users')->assertForbidden();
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
