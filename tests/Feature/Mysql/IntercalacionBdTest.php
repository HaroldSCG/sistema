<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Filament\Pages\Mantenimiento;
use App\Models\User;
use App\Support\IntercalacionBd;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Una base creada con la intercalación por defecto de MySQL 8
 * (utf8mb4_0900_ai_ci): las variables de un procedimiento creado ahí no se
 * pueden comparar con las columnas, que son utf8mb4_unicode_ci. La
 * normalización deja todo en utf8mb4_unicode_ci y el procedimiento funciona.
 */
class IntercalacionBdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! env('MYSQL_PRUEBAS') || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba contra MySQL: active MYSQL_PRUEBAS=1 con una base recién cargada.');
        }
    }

    protected function tearDown(): void
    {
        if (env('MYSQL_PRUEBAS') && config('database.default') === 'mysql') {
            DB::unprepared('DROP PROCEDURE IF EXISTS prv_prueba_intercalacion');
            DB::statement('ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        }

        parent::tearDown();
    }

    public function test_normalizar_corrige_un_procedimiento_creado_con_otra_intercalacion(): void
    {
        $intercalacion = app(IntercalacionBd::class);
        $this->assertTrue($intercalacion->enOrden());

        DB::statement('ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
        DB::unprepared("CREATE PROCEDURE prv_prueba_intercalacion()
            BEGIN
                DECLARE v_nombre VARCHAR(50) DEFAULT 'Matutina';
                SELECT COUNT(*) AS n FROM Jornada WHERE Nombre_jornada <> v_nombre;
            END");

        $this->assertSame('utf8mb4_0900_ai_ci', $intercalacion->diferencias()['base']);
        $this->assertSame(['prv_prueba_intercalacion'], $intercalacion->diferencias()['rutinas']);

        try {
            DB::select('CALL prv_prueba_intercalacion()');
            $this->fail('El procedimiento debió fallar por la intercalación.');
        } catch (QueryException $e) {
            $this->assertSame(1267, $e->errorInfo[1]);
        }

        $admin = User::query()->firstOrCreate(['email' => 'admin-intercalacion@colegio.local'], ['name' => 'Admin', 'password' => 'secreto123']);
        $admin->syncRoles([Rol::Administrador->value]);
        $this->actingAs($admin);
        Livewire::test(Mantenimiento::class)->assertSee('Hay objetos de la base con otra intercalación');

        $this->artisan('bd:intercalacion', ['--revisar' => true])
            ->expectsOutputToContain('prv_prueba_intercalacion')
            ->assertFailed();
        $this->artisan('bd:intercalacion')
            ->expectsOutputToContain('Corregido: base 1, rutinas 1')
            ->assertSuccessful();

        $this->assertTrue($intercalacion->enOrden());
        $this->assertNotEmpty(DB::select('CALL prv_prueba_intercalacion()'));
        Livewire::test(Mantenimiento::class)->assertDontSee('Hay objetos de la base con otra intercalación');
    }
}
