<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Filament\Pages\AuditoriaConsistencia;
use App\Filament\Pages\Mantenimiento;
use App\Filament\Resources\JornadaResource;
use App\Models\Jornada;
use App\Models\User;
use App\Services\MantenimientoService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Meta 9 contra MySQL real: mantenimiento y auditoría de consistencia.
 * Corre antes que las demás pruebas de esta carpeta (orden alfabético)
 * porque necesita la base recién cargada, donde los 32 controles están en
 * OK. Rompe un control a propósito y lo deja como estaba.
 */
class AuditoriaMantenimientoTest extends TestCase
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

    protected function como(string $email, array $roles): void
    {
        $usuario = User::query()->firstOrCreate(['email' => $email], ['name' => $email, 'password' => 'secreto123']);
        $usuario->syncRoles(array_map(fn (Rol $r) => $r->value, $roles));
        $this->flushSession();
        $this->actingAs($usuario);
    }

    /** @return array<string, array<string, mixed>> */
    protected function controles(): array
    {
        return collect(Livewire::test(AuditoriaConsistencia::class)->instance()->controles())->keyBy('Numero')->all();
    }

    public function test_01_paginas_y_permisos(): void
    {
        $this->get('/admin/mantenimiento')->assertOk();
        $this->get('/admin/auditoria')->assertOk();

        $this->como('direccion@colegio.local', [Rol::Direccion]);
        $this->get('/admin/mantenimiento')->assertForbidden();
        $this->get('/admin/auditoria')->assertForbidden();

        $this->como('secre@colegio.local', [Rol::Secretaria]);
        $this->get('/admin/mantenimiento')->assertForbidden();
        $this->get('/admin/auditoria')->assertForbidden();
    }

    public function test_02_auditoria_ok_y_un_control_roto(): void
    {
        $controles = $this->controles();
        $this->assertCount(32, $controles);
        $this->assertSame(['OK'], array_values(array_unique(array_column($controles, 'Resultado'))));
        $this->assertSame('Docentes guía', $controles['03']['Pagina'], 'El Administrador no ve Usuarios.');
        $this->assertNull($controles['30']['Url']);
        // Abre con el indicador de carga y ejecuta el procedimiento después, con cargar().
        Livewire::test(AuditoriaConsistencia::class)
            ->assertSeeHtml('wire:init="cargar"')
            ->assertDontSee('Los 32 controles están en OK')
            ->call('cargar')
            ->assertSee('Los 32 controles están en OK');

        // Una jornada sin días hábiles: control 09 en REVISAR, primero y con enlace a Jornadas.
        $domingo = Jornada::query()->where('Nombre_jornada', 'Domingo')->firstOrFail();
        DB::table('Jornada_dia')->where('ID_jornada', $domingo->ID_jornada)->update(['Activo' => 2]);

        try {
            $pagina = Livewire::test(AuditoriaConsistencia::class)
                ->call('cargar')
                ->assertSee('1 de 32 controles para revisar')
                ->assertSee(JornadaResource::getUrl());
            $primero = $pagina->instance()->controles()[0];
            $this->assertSame(['09', 1, 'REVISAR', 'Jornadas', JornadaResource::getUrl()], [
                $primero['Numero'], $primero['Hallazgos'], $primero['Resultado'], $primero['Pagina'], $primero['Url'],
            ]);
        } finally {
            DB::table('Jornada_dia')->where('ID_jornada', $domingo->ID_jornada)->update(['Activo' => 1]);
        }

        $pagina->callAction('revisar')->assertSee('Los 32 controles están en OK');

        $this->como('superadmin@colegio.local', [Rol::Superadmin]);
        $this->assertSame('Usuarios', $this->controles()['03']['Pagina']);
    }

    public function test_03_mantenimiento(): void
    {
        $servicio = app(MantenimientoService::class);
        $zona = $servicio->minutosZonaEventos();
        $this->assertSame('UTC-06:00', MantenimientoService::textoZona(-360));
        $this->assertSame('UTC+05:30', MantenimientoService::textoZona(330));

        Livewire::test(Mantenimiento::class)
            ->{in_array($zona, [null, -360], true) ? 'assertDontSee' : 'assertSee'}('Los eventos de MySQL guardan la hora en')
            ->assertSee($servicio->programadorEncendido() ? 'está encendido' : 'está apagado')
            ->assertSee('ev_cerrar_asistencia')
            ->assertSee('ev_mantenimiento')
            ->assertSee('Matutina')
            ->assertSee('Aún no se ha ejecutado desde la app')
            ->callAction('ejecutar')
            ->assertNotified('Mantenimiento ejecutado');

        $ultimo = $servicio->ultimoManual();
        $this->assertSame('admin@colegio.local', $ultimo['Usuario']);
        $this->assertSame(0, $ultimo['Historiales_cerrados']);
        Livewire::test(Mantenimiento::class)->assertSee('admin@colegio.local')->assertDontSee('Aún no se ha ejecutado desde la app');
    }
}
