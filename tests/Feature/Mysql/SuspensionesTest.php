<?php

namespace Tests\Feature\Mysql;

use App\Enums\Rol;
use App\Enums\TipoBitacora;
use App\Exceptions\ProcedimientoException;
use App\Filament\Pages\BandejaSolicitudes;
use App\Filament\Pages\PasarLista;
use App\Filament\Pages\PlantillasIncidencia;
use App\Filament\Pages\Suspensiones;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Models\CicloEscolar;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\HistorialEstudiante;
use App\Models\Jornada;
use App\Models\MovimientoBitacora;
use App\Models\NivelAcademico;
use App\Models\SolicitudActitudinal;
use App\Models\User;
use App\Models\Vistas\SuspensionEstudiante;
use App\Services\ProcedimientosService;
use App\Services\SuspensionesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Suspensiones de punta a punta contra MySQL real: reglas de
 * sp_registrar_suspension, el módulo (registrar, vigentes, levantar y
 * anular), el cierre que deja Suspendido, el rechazo del registro de
 * asistencia y la corrección, las métricas, la auditoría, la bitácora y el
 * paso Bandeja → Suspensiones → Plantillas. Mismas condiciones que las
 * otras pruebas de esta carpeta (MYSQL_PRUEBAS=1, base recién cargada).
 *
 * Usa su propia jornada "Prueba SU", hábil los 7 días, que abre dos horas
 * antes de la hora actual: hoy siempre está en registro. Su bimestre 3
 * termina cuatro días después de hoy, para probar el límite del bimestre;
 * por eso no corre antes del 11 de febrero ni después del 26 de diciembre.
 */
class SuspensionesTest extends TestCase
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

        if (now()->hour < 3 || now()->hour >= 22 || now()->lt(now()->setDate(now()->year, 2, 11)) || now()->gt(now()->setDate(now()->year, 12, 26))) {
            $this->markTestSkipped('La jornada de prueba necesita que sean entre las 03:00 y las 22:00, del 11 de febrero al 26 de diciembre.');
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

        $this->jornada = Jornada::query()->updateOrCreate(['Nombre_jornada' => 'Prueba SU'], [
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
                1 => ["{$a}-01-02", "{$a}-01-20"],
                2 => ["{$a}-01-21", "{$a}-02-10"],
                3 => ["{$a}-02-11", $this->finBimestre()],
                4 => [now()->addDays(5)->toDateString(), "{$a}-12-31"],
            ]);
        }

        $pri = NivelAcademico::query()->where('Codigo_nivel', 'PRI')->value('ID_nivel');
        $s = GradoSeccion::query()->firstOrCreate(['Anio' => $this->anio, 'ID_nivel' => $pri, 'Grado' => 5, 'Seccion' => 'S', 'ID_jornada' => $this->jornada->ID_jornada]);

        $ayer = now()->subDay()->toDateString();
        foreach (['E-701' => 'Rosa', 'E-702' => 'Saúl', 'E-703' => 'Tania', 'E-704' => 'Ulises', 'E-705' => 'Vera'] as $codigo => $nombre) {
            $e = Estudiante::query()->firstOrCreate(['Codigo_personal' => $codigo], ['Nombre' => $nombre, 'Apellido' => 'Suspension']);
            if (! DB::table('Historial_estudiante')->where('ID_estudiante', $e->ID_estudiante)->exists()) {
                $sp->inscribirEstudiante($e->ID_estudiante, $s->ID_gradoseccion, $ayer);
            }
        }

        CategoriaIncidenciaActitudinal::query()->firstOrCreate(
            ['Nombre_categoria' => 'Prueba grave SU'],
            ['Nivel_severidad' => 'GRAVE', 'Puntos_min' => 2.00, 'Puntos_max' => 2.00],
        );
    }

    protected function finBimestre(): string
    {
        return now()->addDays(4)->toDateString();
    }

    protected function estudiante(string $codigo): Estudiante
    {
        return Estudiante::query()->where('Codigo_personal', $codigo)->firstOrFail();
    }

    protected function fila(string $codigo): HistorialEstudiante
    {
        return HistorialEstudiante::query()->where('Codigo_personal', $codigo)->latest('ID_historial')->firstOrFail();
    }

    protected function asistenciaHoy(string $codigo): ?object
    {
        return DB::table('Asistencia')->where('ID_estudiante', $this->estudiante($codigo)->ID_estudiante)
            ->where('Fecha', now()->toDateString())->first();
    }

    protected function suspension(string $codigo): SuspensionEstudiante
    {
        return SuspensionEstudiante::query()->where('Codigo_personal', $codigo)->latest('ID_suspension')->firstOrFail();
    }

    protected function suspender(string $codigo, string $desde, string $hasta, string $comentario = 'Pelea en el recreo', ?int $solicitud = null): array
    {
        return app(ProcedimientosService::class)->registrarSuspension($this->estudiante($codigo)->ID_estudiante, $desde, $hasta, $comentario, $solicitud)[0];
    }

    protected function rechazo(callable $llamada): string
    {
        try {
            $llamada();
        } catch (ProcedimientoException $e) {
            return $e->getMessage();
        }

        $this->fail('Se esperaba que la base rechazara la operación.');
    }

    protected function control(string $numero): int
    {
        $filas = DB::select('CALL sp_auditoria_consistencia()');

        foreach ($filas as $f) {
            if (str_starts_with($f->Control, $numero.' ')) {
                return (int) $f->Hallazgos;
            }
        }

        $this->fail("No está el control {$numero}.");
    }

    public function test_01_paginas_y_permisos(): void
    {
        $this->get('/admin/suspensiones')->assertOk()->assertSee('Registrar suspensión');
        $this->get('/admin/suspensiones?vista=historial')->assertOk();
        $this->get('/admin/analitica/suspensiones')->assertOk();

        $this->flushSession();
        $secre = User::query()->firstOrCreate(['email' => 'secre@colegio.local'], ['name' => 'Secre', 'password' => 'secreto123']);
        $secre->syncRoles([Rol::Secretaria->value]);
        $this->actingAs($secre);
        $this->get('/admin/suspensiones')->assertForbidden();
    }

    public function test_02_reglas_al_registrar(): void
    {
        $hoy = now()->toDateString();
        $manana = now()->addDay()->toDateString();

        $this->assertStringContainsString('fecha pasada', $this->rechazo(fn () => $this->suspender('E-705', now()->subDay()->toDateString(), $hoy)));
        $this->assertStringContainsString('comentario', $this->rechazo(fn () => $this->suspender('E-705', $hoy, $hoy, '   ')));
        $this->assertStringContainsString('anterior a la de inicio', $this->rechazo(fn () => $this->suspender('E-705', $manana, $hoy)));
        $this->assertStringContainsString('dentro del bimestre 3', $this->rechazo(fn () => $this->suspender('E-705', $hoy, now()->addDays(5)->toDateString())));
        $this->assertFalse(DB::table('Suspension_estudiante')->where('ID_estudiante', $this->estudiante('E-705')->ID_estudiante)->exists());

        // Hasta el último día del bimestre sí; luego no se puede traslapar.
        $fila = $this->suspender('E-705', now()->addDays(3)->toDateString(), $this->finBimestre());
        $this->assertSame(2, (int) $fila['Dias_lectivos']);
        $this->assertStringContainsString('se cruza', $this->rechazo(fn () => $this->suspender('E-705', $this->finBimestre(), $this->finBimestre())));

        // La tabla solo se escribe por los procedimientos.
        $this->expectExceptionMessage('Modificación directa no permitida');
        DB::table('Suspension_estudiante')->where('ID_suspension', $fila['ID_suspension'])->update(['Comentario' => 'Otro']);
    }

    public function test_03_registrar_desde_el_modulo(): void
    {
        $hoy = now()->toDateString();
        $hasta = now()->addDays(2)->toDateString();

        Livewire::test(Suspensiones::class)
            ->callAction('registrar', data: [
                'estudiante' => $this->estudiante('E-701')->ID_estudiante,
                'fecha_inicio' => $hoy,
                'fecha_fin' => $hasta,
                'comentario' => 'Agresión a un compañero',
            ])
            ->assertNotified('Estudiante suspendido')
            ->assertActionMounted('despuesDeSuspender');

        $s = $this->suspension('E-701');
        $this->assertSame([1, 3, 'En curso', 'admin@colegio.local'], [$s->Estado, (int) $s->Dias_lectivos, $s->Estado_actual, $s->Usuario_registro]);

        // Comentario obligatorio también en el formulario.
        Livewire::test(Suspensiones::class)
            ->callAction('registrar', data: ['estudiante' => $this->estudiante('E-702')->ID_estudiante, 'fecha_inicio' => $hoy, 'fecha_fin' => $hoy, 'comentario' => ''])
            ->assertHasActionErrors(['comentario' => 'required']);

        Livewire::test(Suspensiones::class)
            ->assertCanSeeTableRecords([$s])
            ->set('activeTab', 'historial')
            ->set('anio', $this->anio)
            ->set('bimestre', 3)
            ->assertCanSeeTableRecords([$s])
            ->set('bimestre', 4)
            ->assertCanNotSeeTableRecords([$s]);

        $movimiento = MovimientoBitacora::query()->where('tipo', TipoBitacora::Suspension->value)->latest('id')->firstOrFail();
        $this->assertStringContainsString('Rosa Suspension', $movimiento->descripcion);
        $this->assertStringContainsString('Comentario: Agresión a un compañero', $movimiento->comentario);
    }

    public function test_04_el_suspendido_no_registra_asistencia(): void
    {
        $sp = app(ProcedimientosService::class);
        $estudiante = $this->estudiante('E-701');

        $this->assertStringContainsString('suspendido', $this->rechazo(fn () => $sp->registrarAsistencia($estudiante->ID_estudiante, null, 'QR')));
        $this->assertNull($this->asistenciaHoy('E-701'));

        // En Pasar lista el día de hoy del suspendido se ve Suspendido y no se edita.
        $hoy = now()->toDateString();
        $pagina = Livewire::test(PasarLista::class)->set('seccion', $this->fila('E-701')->ID_gradoseccion);
        $filas = collect($pagina->instance()->matriz()['filas'])->keyBy('codigo');
        $this->assertSame('suspendido', $filas['E-701']['celdas'][$hoy]['clave']);
        $this->assertFalse($filas['E-701']['celdas'][$hoy]['editable']);
        $this->assertSame('sin_registro', $filas['E-702']['celdas'][$hoy]['clave']);
        $pagina->callAction('marcar', data: ['hora' => now()->format('H:i')], arguments: ['estudiante' => $this->fila('E-702')->ID_estudiante, 'fecha' => $hoy])
            ->assertHasNoActionErrors();
        $this->assertSame(2, (int) $this->asistenciaHoy('E-702')->ID_estado);
    }

    public function test_05_cierre_metricas_y_auditoria(): void
    {
        DB::unprepared("SET @asistencia_qr_contexto = 'prueba_suspensiones'");
        DB::statement('CALL prv_cerrar_asistencia_dia(?, ?, ?, @generadas)', [$this->jornada->ID_jornada, now()->toDateString(), 'prueba']);
        DB::unprepared('SET @asistencia_qr_contexto = NULL');

        $suspendido = $this->asistenciaHoy('E-701');
        $this->assertSame([4, 'Sistema', null], [(int) $suspendido->ID_estado, $suspendido->Metodo_registro, $suspendido->Hora]);
        $this->assertStringStartsWith('Suspendido: ', $suspendido->Observacion);
        $this->assertSame(3, (int) $this->asistenciaHoy('E-703')->ID_estado);
        // Las ausencias generadas no cuentan al suspendido (E-703, E-704 y E-705).
        $this->assertSame(3, (int) DB::selectOne('SELECT @generadas AS g')->g);

        // El día Suspendido no cuenta en las métricas.
        $this->assertSame(0, (int) DB::table('v_asistencia_detalle')->where('ID_asistencia', $suspendido->ID_asistencia)->value('Cuenta_en_metricas'));
        $this->assertSame(1, (int) DB::table('v_asistencia_detalle')->where('ID_asistencia', $this->asistenciaHoy('E-703')->ID_asistencia)->value('Cuenta_en_metricas'));

        $sp = app(ProcedimientosService::class);
        $this->assertStringContainsString('suspensión', $this->rechazo(fn () => $sp->corregirAsistencia($suspendido->ID_asistencia, null, null, 'Prueba')));
        $this->assertStringContainsString('ausencias', $this->rechazo(fn () => $sp->solicitarJustificacion($suspendido->ID_asistencia, 'Enfermedad', 'Prueba')));

        // Una suspensión que empieza hoy, registrada después del cierre, deja Suspendido el Ausente de hoy.
        $this->suspender('E-704', now()->toDateString(), now()->toDateString(), 'Suspensión de un día');
        $this->assertSame(4, (int) $this->asistenciaHoy('E-704')->ID_estado);
        $this->assertSame(3, (int) $this->asistenciaHoy('E-703')->ID_estado);

        foreach (['33', '34', '35'] as $numero) {
            $this->assertSame(0, $this->control($numero), "Control {$numero}");
        }
    }

    public function test_06_levantar_y_anular(): void
    {
        $sp = app(ProcedimientosService::class);

        // Hoy ya quedó Suspendido: no se puede regresar hoy, sí mañana.
        $s = $this->suspension('E-701');
        $this->assertStringContainsString('Suspendido', $this->rechazo(fn () => $sp->levantarSuspension($s->ID_suspension, now()->toDateString(), 'Acuerdo')));

        Livewire::test(Suspensiones::class)
            ->callTableAction('levantar', $s, data: ['regreso' => now()->addDay()->toDateString(), 'motivo' => 'Acuerdo con los padres'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Suspensión levantada');
        $s->refresh();
        $this->assertSame([1, now()->toDateString(), now()->addDays(2)->toDateString(), 1], [$s->Estado, $s->Fecha_fin->toDateString(), $s->Fecha_fin_original->toDateString(), (int) $s->Levantada]);
        $this->assertSame(4, (int) $this->asistenciaHoy('E-701')->ID_estado, 'El día ya cerrado no cambia.');

        // La que aún no empieza queda anulada.
        $futura = $this->suspension('E-705');
        Livewire::test(Suspensiones::class)
            ->callTableAction('levantar', $futura, data: ['regreso' => $futura->Fecha_inicio->toDateString(), 'motivo' => 'Se reconsideró'])
            ->assertNotified('Suspensión anulada');
        $this->assertSame([2, 'Anulada'], [$futura->refresh()->Estado, $futura->Estado_actual]);
        $this->assertTrue(MovimientoBitacora::query()->where('tipo', TipoBitacora::SuspensionLevantada->value)->exists());
    }

    public function test_07_bandeja_suspensiones_y_plantillas(): void
    {
        $sp = app(ProcedimientosService::class);
        $estudiante = $this->estudiante('E-703');
        $categoria = CategoriaIncidenciaActitudinal::query()->where('Nombre_categoria', 'Prueba grave SU')->firstOrFail();
        $sp->solicitarIncidenciaActitudinal($estudiante->ID_estudiante, $categoria->ID_categoria, '2.00', now()->toDateString(), 'Pelea');
        $solicitud = SolicitudActitudinal::query()->latest('ID_solicitud')->firstOrFail();

        // Al aprobar una falta se pregunta qué sigue.
        Livewire::test(BandejaSolicitudes::class)
            ->callTableAction('aprobar', $solicitud, data: ['comentario' => 'Se confirmó'])
            ->assertNotified('Solicitud aprobada')
            ->assertActionMounted('siguientePaso')
            ->callMountedAction()
            ->assertRedirect(Suspensiones::getUrl(['solicitud' => $solicitud->ID_solicitud]));

        // Suspensiones abre el registro con el estudiante de la incidencia.
        $desde = now()->addDay()->toDateString();
        Livewire::withQueryParams(['solicitud' => $solicitud->ID_solicitud])
            ->test(Suspensiones::class)
            ->assertSet('defaultAction', 'registrar')
            ->call('mountAction', 'registrar', ['solicitud' => $solicitud->ID_solicitud])
            ->assertActionMounted('registrar')
            ->assertActionDataSet(['estudiante' => $estudiante->ID_estudiante, 'solicitud' => $solicitud->ID_solicitud])
            ->setActionData(['fecha_inicio' => $desde, 'fecha_fin' => $desde, 'comentario' => 'Suspensión por pelea'])
            ->callMountedAction()
            ->assertNotified('Estudiante suspendido')
            ->assertActionMounted('despuesDeSuspender');

        $s = $this->suspension('E-703');
        $this->assertSame([$solicitud->ID_solicitud, 'Prueba grave SU'], [(int) $s->ID_solicitud, $s->Categoria_incidencia]);

        // Plantillas llega con la incidencia y la suspensión cargadas.
        $datos = Livewire::withQueryParams(['suspension' => $s->ID_suspension])
            ->test(PlantillasIncidencia::class)
            ->assertSet('solicitud', $solicitud->ID_solicitud)
            ->instance()->datosIniciales();
        $this->assertSame($s->ID_suspension, $datos['suspension']['id']);
        $this->assertSame($desde, $datos['suspension']['inicio']);
        $this->assertSame(1, $datos['suspension']['dias']);
        $this->assertSame(Carbon::parse($desde)->addDay()->toDateString(), $datos['suspension']['regreso']);
        $this->assertSame('Suspensión por pelea', $datos['suspension']['motivo']);
    }

    public function test_08_permiso_justificado(): void
    {
        $sp = app(ProcedimientosService::class);
        $hoy = now()->toDateString();
        $ayer = now()->subDay()->toDateString();

        // Reglas propias del tipo.
        $this->assertStringContainsString('pasada', $this->rechazo(fn () => $this->suspender('E-705', $ayer, $hoy)));
        $this->assertStringContainsString('motivo', $this->rechazo(fn () => $sp->registrarSuspension($this->estudiante('E-705')->ID_estudiante, $ayer, $hoy, 'Gripe', null, 'Justificada')));
        $this->assertStringContainsString('inválido', $this->rechazo(fn () => $sp->registrarSuspension($this->estudiante('E-705')->ID_estudiante, $hoy, $hoy, 'Gripe', null, 'Otra cosa')));
        $solicitud = (int) SolicitudActitudinal::query()->where('ID_estudiante', $this->estudiante('E-703')->ID_estudiante)->value('ID_solicitud');
        $this->assertStringContainsString('incidencia', $this->rechazo(fn () => $sp->registrarSuspension($this->estudiante('E-703')->ID_estudiante, $hoy, $hoy, 'Gripe', $solicitud, 'Justificada', 'Médico')));

        // Una ausencia con justificación pendiente se resuelve primero.
        $sp->solicitarJustificacion($this->asistenciaHoy('E-705')->ID_asistencia, 'Enfermedad', 'Estaba enfermo');
        $this->assertStringContainsString('pendiente', $this->rechazo(fn () => $sp->registrarSuspension($this->estudiante('E-705')->ID_estudiante, $ayer, $hoy, 'Gripe', null, 'Justificada', 'Médico')));

        // Desde ayer (pasado): la Tarde de hoy no cambia; ayer queda Justificado al cerrar.
        $fila = $sp->registrarSuspension($this->estudiante('E-702')->ID_estudiante, $ayer, $hoy, 'Cita en el hospital', null, 'Justificada', 'Médico')[0];
        $this->assertSame(['Justificada', 'Médico', 0], [$fila['Tipo'], $fila['Motivo'], (int) $fila['Dias_justificados']]);
        $this->assertSame(2, (int) $this->asistenciaHoy('E-702')->ID_estado);

        // La Ausente de hoy (ya cerrado) pasa a Justificado.
        $fila = $sp->registrarSuspension($this->estudiante('E-703')->ID_estudiante, $hoy, $hoy, 'Velorio de su abuelo', null, 'Justificada', 'Familiar')[0];
        $this->assertSame(1, (int) $fila['Dias_justificados']);
        $justificado = $this->asistenciaHoy('E-703');
        $this->assertSame([5, 'Sistema', null], [(int) $justificado->ID_estado, $justificado->Metodo_registro, $justificado->Hora]);
        $this->assertStringStartsWith('Justificado: ', $justificado->Observacion);
        $this->assertSame(0, (int) DB::table('v_asistencia_detalle')->where('ID_asistencia', $justificado->ID_asistencia)->value('Cuenta_en_metricas'));
        $this->assertStringContainsString('permiso justificado', $this->rechazo(fn () => $sp->corregirAsistencia($justificado->ID_asistencia, null, null, 'Prueba')));
        $this->assertStringContainsString('ausencias', $this->rechazo(fn () => $sp->solicitarJustificacion($justificado->ID_asistencia, 'Enfermedad', 'Prueba')));

        // Desde el módulo, para un estudiante sin registro hoy: no puede marcar llegada.
        $nuevo = Estudiante::query()->firstOrCreate(['Codigo_personal' => 'E-706'], ['Nombre' => 'Wendy', 'Apellido' => 'Suspension']);
        if (! DB::table('Historial_estudiante')->where('ID_estudiante', $nuevo->ID_estudiante)->exists()) {
            $sp->inscribirEstudiante($nuevo->ID_estudiante, $this->fila('E-701')->ID_gradoseccion, $ayer);
        }
        Livewire::test(Suspensiones::class)
            ->callAction('registrarPermiso', data: [
                'estudiante' => $nuevo->ID_estudiante, 'motivo' => 'Médico', 'fecha_inicio' => $hoy, 'fecha_fin' => $hoy, 'comentario' => 'Reposo médico',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Permiso justificado registrado');
        $this->assertStringContainsString('permiso justificado', $this->rechazo(fn () => $sp->registrarAsistencia($nuevo->ID_estudiante, null, 'QR')));

        // Pasar lista: el día pendiente de cierre ya se ve Justificado, sin editar.
        $filas = collect(Livewire::test(PasarLista::class)->set('seccion', $this->fila('E-701')->ID_gradoseccion)->instance()->matriz()['filas'])->keyBy('codigo');
        $this->assertSame(['justificado', false], [$filas['E-706']['celdas'][$hoy]['clave'], $filas['E-706']['celdas'][$hoy]['editable']]);
        $this->assertSame('justificado', $filas['E-703']['celdas'][$hoy]['clave']);

        // El cierre deja Justificado (no Ausente) en los días del permiso.
        DB::unprepared("SET @asistencia_qr_contexto = 'prueba_suspensiones'");
        DB::statement('CALL prv_cerrar_asistencia_dia(?, ?, ?, @generadas)', [$this->jornada->ID_jornada, $ayer, 'prueba']);
        DB::statement('CALL prv_cerrar_asistencia_dia(?, ?, ?, @generadas)', [$this->jornada->ID_jornada, $hoy, 'prueba']);
        DB::unprepared('SET @asistencia_qr_contexto = NULL');
        $this->assertSame(5, (int) DB::table('Asistencia')->where('ID_estudiante', $this->estudiante('E-702')->ID_estudiante)->where('Fecha', $ayer)->value('ID_estado'));
        $this->assertSame(5, (int) $this->asistenciaHoy('E-706')->ID_estado);
        $this->assertSame(3, (int) DB::table('Asistencia')->where('ID_estudiante', $this->estudiante('E-705')->ID_estudiante)->where('Fecha', $ayer)->value('ID_estado'));

        foreach (['33', '34', '35'] as $numero) {
            $this->assertSame(0, $this->control($numero), "Control {$numero}");
        }

        // El módulo filtra por tipo; Plantillas solo ofrece las disciplinarias.
        Livewire::test(Suspensiones::class)
            ->filterTable('tipo', 'Justificada')
            ->assertCanSeeTableRecords([$this->suspension('E-706')])
            ->assertCanNotSeeTableRecords([$this->suspension('E-701')]);
        $this->assertSame(['Disciplinaria'], array_values(array_unique(array_map(
            fn ($p) => DB::table('Suspension_estudiante')->where('ID_suspension', $p['id'])->value('Tipo'),
            app(SuspensionesService::class)->listaPlantilla($this->estudiante('E-703')->ID_estudiante),
        ))));

        // Gráficas del año.
        Livewire::test(Suspensiones::class)
            ->set('activeTab', 'graficas')
            ->assertSee('Registradas por mes')
            ->assertSee('Días lectivos por motivo')
            ->assertSee('Estudiantes con más días');
        $g = app(SuspensionesService::class)->graficas($this->anio);
        $this->assertGreaterThanOrEqual(3, $g['resumen']['justificadas']);
        $this->assertGreaterThan(0, $g['resumen']['dias_justificado']);

        $movimiento = MovimientoBitacora::query()->where('tipo', TipoBitacora::Suspension->value)->latest('id')->firstOrFail();
        $this->assertStringContainsString('permiso justificado (Médico)', $movimiento->descripcion);
    }
}
