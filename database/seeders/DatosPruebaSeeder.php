<?php

namespace Database\Seeders;

use App\Enums\Rol;
use App\Exceptions\ProcedimientoException;
use App\Models\User;
use App\Services\ProcedimientosService;
use App\Services\UsuarioDocenteService;
use Carbon\CarbonImmutable;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Datos de prueba para demostrar el sistema (php artisan datos:prueba).
 *
 * Llena el año en curso: bimestres, feriados, carreras, secciones, docentes
 * con su usuario, estudiantes, inscripciones (con traslados y retiros),
 * asistencia de todos los días lectivos ya pasados, cierres, correcciones,
 * justificaciones e incidencias actitudinales.
 *
 * Las operaciones de configuración y matrícula pasan por los sp_* (con
 * ProcedimientosService, como la interfaz). La asistencia, las
 * justificaciones y las incidencias se insertan en bloque con la marca
 *
 * @asistencia_qr_contexto, igual que los procedimientos: así pueden llevar
 * la fecha y hora reales de cada día pasado, y los triggers siguen
 * validando cada fila (día lectivo, horario, inscripción, punteos, etc.).
 *
 * Se ejecuta una sola vez sobre una base recién creada: los registros de
 * asistencia e historial no se borran, así que si el año ya tiene secciones
 * el seeder se detiene sin tocar nada.
 */
class DatosPruebaSeeder extends Seeder
{
    /** Estudiantes promedio por sección (varía ±20 %). */
    public int $alumnosPorSeccion = 22;

    /** Estudiantes activos sin inscribir, para probar la inscripción masiva. */
    public int $sinInscribir = 15;

    /** Contraseña de todas las cuentas de prueba. */
    public string $clave = 'demo1234';

    /** Semilla de Faker y del azar: la misma semilla genera los mismos datos. */
    public ?int $semilla = 2026;

    /** Fin del 4.º bimestre (mes-día). Por defecto llega a fin de noviembre para que hoy sea día lectivo en la demostración. */
    public string $finCiclo = '11-27';

    /** @var callable(string): void */
    public $informar;

    protected Generator $faker;

    protected ProcedimientosService $sp;

    protected CarbonImmutable $hoy;

    protected int $anio;

    /** @var array<int, array{ID_jornada:int, Nombre_jornada:string, Hora_inicio:string, Hora_fin:string, Tolerancia_min:int, Anticipacion_min:int}> */
    protected array $jornadas = [];

    /** @var array<int, array<string, int>> ID_jornada => [fecha => ID_periodo] solo días lectivos ya pasados o de hoy */
    protected array $diasLectivos = [];

    /** @var array<int, array{inicio:string, fin:string, unidad:int}> ID_periodo_jornada por jornada => bimestres */
    protected array $bimestres = [];

    /** @var array<int, array{id:int, jornada:int, nivel:string, grado:int, carrera:?int}> */
    protected array $secciones = [];

    /** @var array<int, list<array{correo:string, inicio:string, fin:?string}>> ID_gradoseccion => docentes */
    protected array $docentesSeccion = [];

    /** @var array<int, array{codigo:string, perfil:string, seccion:?int, inicio?:string, retirado?:bool}> ID_estudiante => datos */
    protected array $estudiantes = [];

    /** @var array<string, string> correos de las cuentas por rol */
    protected array $correos = [];

    /** @var array<string, true> */
    protected array $codigosUsados = [];

    public function run(): void
    {
        $this->informar ??= fn (string $texto) => $this->command?->info($texto);
        $this->faker = FakerFactory::create('es_ES');

        if ($this->semilla !== null) {
            $this->faker->seed($this->semilla);
            mt_srand($this->semilla);
        }

        $this->sp = app(ProcedimientosService::class);
        $this->hoy = CarbonImmutable::parse(DB::selectOne('SELECT fn_hoy() AS hoy')->hoy);
        $this->anio = $this->hoy->year;

        $this->verificarBaseVacia();

        $eventoPausado = $this->pausarCierreAutomatico();

        try {
            $this->call(RolesSeeder::class);
            $this->crearCuentas();
            $this->configurarAnio();
            $this->registrarDiasNoLaborables();
            $this->cargarCalendario();
            $this->crearSecciones();
            $this->crearDocentesYAsignaciones();
            $this->crearEstudiantes();
            $this->inscribirEstudiantes();
            $this->generarAsistencia();
            $this->generarCorrecciones();
            $this->generarJustificaciones();
            $this->sp->mantenimiento();
            $this->generarIncidencias();
            $this->desactivarRetirados();
            $this->sp->mantenimiento();
        } finally {
            DB::statement('SET @asistencia_qr_contexto = NULL');
            Auth::forgetUser();

            if ($eventoPausado) {
                DB::statement('ALTER EVENT ev_cerrar_asistencia ENABLE');
            }
        }

        $this->resumen();
    }

    // --- Preparación ------------------------------------------------------

    protected function verificarBaseVacia(): void
    {
        if (DB::table('Grado_seccion')->where('Anio', $this->anio)->exists()) {
            throw new RuntimeException(
                "El año {$this->anio} ya tiene secciones. Los datos de prueba se cargan sobre una base nueva: "
                .'vuelva a ejecutar los scripts de database/bd/mysql, php artisan migrate y php artisan db:seed.'
            );
        }
    }

    /**
     * El evento ev_cerrar_asistencia genera ausencias cada minuto; si corre
     * a mitad de la carga, marcaría Ausente a todos en los días pasados.
     * Se pausa mientras dura el seeder y se reactiva al final.
     */
    protected function pausarCierreAutomatico(): bool
    {
        try {
            $evento = DB::selectOne(
                "SELECT STATUS AS estado FROM information_schema.EVENTS
                  WHERE EVENT_SCHEMA = DATABASE() AND EVENT_NAME = 'ev_cerrar_asistencia'"
            );

            if ($evento?->estado === 'ENABLED') {
                DB::statement('ALTER EVENT ev_cerrar_asistencia DISABLE');

                return true;
            }
        } catch (Throwable $e) {
            $this->aviso('No se pudo pausar ev_cerrar_asistencia ('.$e->getMessage().'). Si el programador de eventos está encendido, apáguelo durante la carga.');
        }

        return false;
    }

    protected function crearCuentas(): void
    {
        $this->informar('Cuentas de prueba');

        $cuentas = [
            'admin' => ['Administración', Rol::Administrador],
            'direccion' => ['Dirección', Rol::Direccion],
            'secretaria' => ['Secretaría', Rol::Secretaria],
            'lector' => ['Lector QR entrada', Rol::LectorQr],
        ];

        foreach ($cuentas as $usuario => [$nombre, $rol]) {
            $correo = "{$usuario}@colegio.local";
            $cuenta = User::query()->firstOrCreate(
                ['email' => $correo],
                ['name' => $nombre, 'password' => $this->clave],
            );
            $cuenta->syncRoles([$rol->value]);
            $this->correos[$usuario] = $correo;
        }

        // Los procedimientos registran el correo del usuario autenticado.
        Auth::setUser(User::query()->firstWhere('email', $this->correos['admin']));
    }

    protected function configurarAnio(): void
    {
        $this->informar("Año {$this->anio} y bimestres");

        if (! DB::table('Ciclo_escolar')->where('Anio', $this->anio)->exists()) {
            $this->sp->crearAnioAcademico($this->anio);
        }

        $a = $this->anio;
        $bimestres = [
            1 => ["{$a}-01-12", "{$a}-03-20"],
            2 => ["{$a}-03-21", "{$a}-05-22"],
            3 => ["{$a}-05-23", "{$a}-07-31"],
            4 => ["{$a}-08-01", "{$a}-{$this->finCiclo}"],
        ];

        $this->jornadas = collect(DB::select('SELECT * FROM Jornada ORDER BY ID_jornada'))
            ->map(fn ($j) => (array) $j)
            ->keyBy('ID_jornada')
            ->all();

        foreach (array_keys($this->jornadas) as $idJornada) {
            $configurada = DB::table('Periodo_jornada as pj')
                ->join('Periodo_acad as p', 'p.ID_periodo', '=', 'pj.ID_periodo')
                ->where('p.Anio', $this->anio)
                ->where('pj.ID_jornada', $idJornada)
                ->whereNotNull('pj.Fecha_inicio')
                ->exists();

            if (! $configurada) {
                $this->sp->configurarBimestresJornada($this->anio, $idJornada, $bimestres);
            }
        }
    }

    protected function registrarDiasNoLaborables(): void
    {
        $this->informar('Feriados y vacaciones');

        $a = $this->anio;
        $pascua = $this->domingoDePascua($a);

        $dias = [
            [$pascua->subDays(6), 'SUSPENSION', 'Vacaciones de Semana Santa'],
            [$pascua->subDays(5), 'SUSPENSION', 'Vacaciones de Semana Santa'],
            [$pascua->subDays(4), 'SUSPENSION', 'Vacaciones de Semana Santa'],
            [$pascua->subDays(3), 'FERIADO', 'Jueves Santo'],
            [$pascua->subDays(2), 'FERIADO', 'Viernes Santo'],
            [$pascua->subDays(1), 'FERIADO', 'Sábado de Gloria'],
            [CarbonImmutable::create($a, 5, 1), 'FERIADO', 'Día del Trabajo'],
            [CarbonImmutable::create($a, 6, 25), 'FERIADO', 'Día del Maestro'],
            [CarbonImmutable::create($a, 6, 30), 'FERIADO', 'Día del Ejército'],
            [CarbonImmutable::create($a, 8, 15), 'FERIADO', 'Día de la Asunción'],
            [CarbonImmutable::create($a, 9, 15), 'FERIADO', 'Día de la Independencia'],
            [CarbonImmutable::create($a, 10, 20), 'FERIADO', 'Día de la Revolución'],
            [CarbonImmutable::create($a, 11, 1), 'FERIADO', 'Día de Todos los Santos'],
        ];

        // Vacaciones de medio año: la semana que contiene el 25 de junio.
        $lunes = CarbonImmutable::create($a, 6, 25)->startOfWeek();
        for ($i = 0; $i < 5; $i++) {
            $dia = $lunes->addDays($i);
            if ($dia->format('m-d') !== '06-25') {
                $dias[] = [$dia, 'SUSPENSION', 'Vacaciones de medio año'];
            }
        }

        foreach ($dias as [$fecha, $tipo, $motivo]) {
            $this->sp->registrarDiaNoLaborable(null, $fecha->toDateString(), $tipo, $motivo);
        }

        // Una suspensión solo de la jornada vespertina.
        $this->sp->registrarDiaNoLaborable(2, "{$a}-04-17", 'SUSPENSION', 'Corte de energía eléctrica en el edificio');
    }

    /** Días lectivos pasados de cada jornada y bimestre de cada uno. */
    protected function cargarCalendario(): void
    {
        foreach (array_keys($this->jornadas) as $idJornada) {
            $periodos = DB::select(
                'SELECT pj.ID_periodo, p.Unidad, pj.Fecha_inicio, pj.Fecha_fin
                   FROM Periodo_jornada pj JOIN Periodo_acad p ON p.ID_periodo = pj.ID_periodo
                  WHERE p.Anio = ? AND pj.ID_jornada = ? ORDER BY p.Unidad',
                [$this->anio, $idJornada]
            );

            $this->bimestres[$idJornada] = [];
            $this->diasLectivos[$idJornada] = [];

            foreach ($periodos as $p) {
                $this->bimestres[$idJornada][$p->ID_periodo] = [
                    'inicio' => $p->Fecha_inicio, 'fin' => $p->Fecha_fin, 'unidad' => (int) $p->Unidad,
                ];
            }

            $lectivos = DB::select(
                'WITH RECURSIVE dias (d) AS (
                     SELECT ? UNION ALL SELECT d + INTERVAL 1 DAY FROM dias WHERE d < ?
                 )
                 SELECT d, fn_periodo_de_fecha(?, d) AS periodo FROM dias WHERE fn_es_dia_lectivo(?, d) = 1',
                ["{$this->anio}-01-01", $this->hoy->toDateString(), $idJornada, $idJornada]
            );

            foreach ($lectivos as $dia) {
                $this->diasLectivos[$idJornada][$dia->d] = (int) $dia->periodo;
            }
        }
    }

    // --- Estructura académica ---------------------------------------------

    protected function crearSecciones(): void
    {
        $this->informar('Carreras y secciones');

        $carreras = [];
        foreach (['Bachillerato en Ciencias y Letras', 'Bachillerato en Computación', 'Perito Contador', 'Magisterio de Educación Primaria'] as $nombre) {
            $carreras[$nombre] = DB::table('Carrera')->where('Nombre_carrera', $nombre)->value('ID_carrera')
                ?? DB::table('Carrera')->insertGetId(['Nombre_carrera' => $nombre]);
        }

        $niveles = DB::table('Nivel_academico')->pluck('ID_nivel', 'Codigo_nivel');

        // [jornada, nivel, grados, secciones, carrera]
        $plan = [
            [1, 'PRE', [1, 2, 3], ['A'], null],
            [1, 'PRI', [1, 2, 3, 4, 5, 6], ['A', 'B'], null],
            [1, 'BAS', [1, 2, 3], ['A', 'B'], null],
            [2, 'BAS', [1, 2, 3], ['C'], null],
            [2, 'DIV', [1, 2, 3], ['A'], 'Bachillerato en Computación'],
            [2, 'DIV', [1, 2, 3], ['A'], 'Magisterio de Educación Primaria'],
            [3, 'DIV', [1, 2, 3], ['A'], 'Perito Contador'],
            [4, 'DIV', [1, 2], ['A'], 'Bachillerato en Ciencias y Letras'],
        ];

        foreach ($plan as [$jornada, $nivel, $grados, $letras, $carrera]) {
            foreach ($grados as $grado) {
                foreach ($letras as $letra) {
                    $id = DB::table('Grado_seccion')->insertGetId([
                        'Anio' => $this->anio,
                        'ID_nivel' => $niveles[$nivel],
                        'Grado' => $grado,
                        'Seccion' => $letra,
                        'ID_jornada' => $jornada,
                        'ID_carrera' => $carrera ? $carreras[$carrera] : null,
                    ]);

                    $this->secciones[$id] = [
                        'id' => $id, 'jornada' => $jornada, 'nivel' => $nivel,
                        'grado' => $grado, 'carrera' => $carrera ? $carreras[$carrera] : null,
                    ];
                }
            }
        }
    }

    protected function crearDocentesYAsignaciones(): void
    {
        $this->informar('Docentes guía y asignaciones');

        $servicio = app(UsuarioDocenteService::class);
        $docentes = [];
        $total = count($this->secciones) + 3;
        $correosUsados = [];

        for ($i = 1; $i <= $total; $i++) {
            $sexo = $this->faker->randomElement(['male', 'female']);
            $nombre = $this->faker->firstName($sexo);
            $apellido = $this->faker->lastName().' '.$this->faker->lastName();
            $base = $this->sinTildes(mb_strtolower(explode(' ', $nombre)[0].'.'.explode(' ', $apellido)[0]));
            $correo = "{$base}@colegio.local";
            for ($n = 2; isset($correosUsados[$correo]); $n++) {
                $correo = "{$base}{$n}@colegio.local";
            }
            $correosUsados[$correo] = true;

            $usuario = $servicio->crear([
                'email' => $correo,
                'password' => $this->clave,
                'roles' => [],
                'es_docente' => true,
                'docente' => [
                    'Nombre' => $nombre,
                    'Apellido' => $apellido,
                    'Codigo_docente' => sprintf('DOC-%03d', $i),
                    'Telefono' => $this->faker->numerify(($this->faker->boolean() ? '5' : '4').'###-####'),
                    'Fecha_ingreso' => $this->faker->dateTimeBetween('-15 years', "{$this->anio}-01-05")->format('Y-m-d'),
                ],
            ]);

            $docentes[] = ['id' => $usuario->docente->ID_docente, 'correo' => $correo];
        }

        $extras = array_splice($docentes, count($this->secciones));

        foreach (array_values($this->secciones) as $i => $seccion) {
            $docente = $docentes[$i];
            $inicioSeccion = $this->inicioCiclo($seccion['jornada']);
            $this->sp->asignarDocente($seccion['id'], $docente['id'], $inicioSeccion);
            $this->docentesSeccion[$seccion['id']] = [['correo' => $docente['correo'], 'inicio' => $inicioSeccion, 'fin' => null]];
        }

        // Dos cambios de docente a mitad de año; el tercer docente extra queda libre.
        $cambios = [
            [array_keys($this->secciones)[3], $extras[0], 'Licencia por maternidad'],
            [array_keys($this->secciones)[10], $extras[1], 'Renuncia del docente'],
        ];
        $fechaCambio = $this->primerLectivoDesde(1, "{$this->anio}-06-01");

        if ($fechaCambio !== null && $fechaCambio <= $this->hoy->toDateString()) {
            foreach ($cambios as [$idSeccion, $docente, $motivo]) {
                $this->sp->cambiarDocente($idSeccion, $docente['id'], $fechaCambio, $motivo);
                $anterior = CarbonImmutable::parse($fechaCambio)->subDay()->toDateString();
                $this->docentesSeccion[$idSeccion][0]['fin'] = $anterior;
                $this->docentesSeccion[$idSeccion][] = ['correo' => $docente['correo'], 'inicio' => $fechaCambio, 'fin' => null];
            }
        }
    }

    // --- Estudiantes y matrícula ------------------------------------------

    protected function crearEstudiantes(): void
    {
        $this->informar('Estudiantes');

        $this->codigosUsados = DB::table('Estudiante')->pluck('Codigo_personal')
            ->mapWithKeys(fn ($c) => [mb_strtoupper($c) => true])->all();

        $cupos = [];
        foreach ($this->secciones as $id => $seccion) {
            $cupos[$id] = max(8, (int) round($this->alumnosPorSeccion * $this->faker->randomFloat(2, 0.8, 1.2)));
        }

        $filas = [];
        $destino = [];
        foreach ($cupos as $idSeccion => $cupo) {
            for ($i = 0; $i < $cupo; $i++) {
                $filas[] = $this->datosEstudiante();
                $destino[] = $idSeccion;
            }
        }
        for ($i = 0; $i < $this->sinInscribir; $i++) {
            $filas[] = $this->datosEstudiante();
            $destino[] = null;
        }

        foreach (array_chunk($filas, 500) as $bloque) {
            DB::table('Estudiante')->insert($bloque);
        }

        $ids = DB::table('Estudiante')
            ->whereIn('Codigo_personal', array_column($filas, 'Codigo_personal'))
            ->pluck('ID_estudiante', 'Codigo_personal');

        foreach ($filas as $i => $fila) {
            $perfil = $this->faker->randomElement(array_merge(
                array_fill(0, 70, 'regular'), array_fill(0, 20, 'irregular'), array_fill(0, 10, 'riesgo')
            ));
            $this->estudiantes[$ids[$fila['Codigo_personal']]] = [
                'codigo' => $fila['Codigo_personal'],
                'perfil' => $perfil,
                'seccion' => $destino[$i],
            ];
        }
    }

    /** @return array{Nombre:string, Apellido:string, Codigo_personal:string} */
    protected function datosEstudiante(): array
    {
        $sexo = $this->faker->randomElement(['male', 'female']);
        $nombre = $this->faker->firstName($sexo);
        if ($this->faker->boolean(55)) {
            $nombre .= ' '.$this->faker->firstName($sexo);
        }

        return [
            'Nombre' => mb_substr($nombre, 0, 50),
            'Apellido' => mb_substr($this->faker->lastName().' '.$this->faker->lastName(), 0, 50),
            'Codigo_personal' => $this->codigoUnico(),
        ];
    }

    /**
     * Código de 6 caracteres con letras y números (al menos uno de cada),
     * sin repetir. Se omiten O, 0, I y 1 para que no se confundan al leerlos.
     */
    protected function codigoUnico(): string
    {
        $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $numeros = '23456789';
        $todos = $letras.$numeros;

        do {
            $codigo = '';
            for ($i = 0; $i < 6; $i++) {
                $codigo .= $todos[$this->faker->numberBetween(0, strlen($todos) - 1)];
            }
        } while (
            isset($this->codigosUsados[$codigo])
            || strpbrk($codigo, $letras) === false
            || strpbrk($codigo, $numeros) === false
        );

        $this->codigosUsados[$codigo] = true;

        return $codigo;
    }

    protected function inscribirEstudiantes(): void
    {
        $this->informar('Inscripciones, traslados y retiros');

        foreach ($this->estudiantes as $id => $estudiante) {
            $idSeccion = $estudiante['seccion'];
            if ($idSeccion === null) {
                continue;
            }

            $jornada = $this->secciones[$idSeccion]['jornada'];
            $fecha = $this->inicioCiclo($jornada);
            $observacion = null;

            // Algunos se inscriben tarde, durante el primer o segundo bimestre.
            if ($this->faker->boolean(5)) {
                $fecha = $this->lectivoAlAzar($jornada, $fecha, "{$this->anio}-05-15") ?? $fecha;
                $observacion = 'Inscripción tardía';
            }

            $this->sp->inscribirEstudiante($id, $idSeccion, $fecha, $observacion);
            $this->estudiantes[$id]['inicio'] = $fecha;
        }

        // Traslados entre secciones del mismo grado (pueden cambiar de jornada).
        $candidatos = $this->faker->randomElements(
            array_keys(array_filter($this->estudiantes, fn ($e) => $e['seccion'] !== null)),
            (int) round(count($this->estudiantes) * 0.02)
        );

        foreach ($candidatos as $idEstudiante) {
            $origen = $this->secciones[$this->estudiantes[$idEstudiante]['seccion']];
            $opciones = array_filter($this->secciones, fn ($s) => $s['id'] !== $origen['id']
                && $s['nivel'] === $origen['nivel'] && $s['grado'] === $origen['grado']
                && ($origen['nivel'] !== 'DIV' || $s['carrera'] === $origen['carrera'] || $this->faker->boolean(30)));

            $fecha = $this->lectivoAlAzar($origen['jornada'], "{$this->anio}-04-01", "{$this->anio}-08-31");
            if ($opciones === [] || $fecha === null || $fecha >= $this->hoy->toDateString()
                || $fecha <= $this->estudiantes[$idEstudiante]['inicio']) {
                continue;
            }

            $destino = $this->faker->randomElement($opciones);
            try {
                $this->sp->trasladarEstudiante($idEstudiante, $destino['id'], $fecha, $this->faker->randomElement([
                    'Cambio de horario de trabajo de los padres',
                    'Solicitud de los padres',
                    'Reubicación por cupo',
                    'Recomendación de orientación',
                ]));
                $this->estudiantes[$idEstudiante]['seccion'] = $destino['id'];
            } catch (ProcedimientoException $e) {
                $this->aviso("Traslado omitido ({$this->estudiantes[$idEstudiante]['codigo']}): {$e->getMessage()}");
            }
        }

        // Retiros: se cierran ahora y se desactivan al final, cuando ya tienen su asistencia.
        $restantes = array_diff(array_keys(array_filter($this->estudiantes, fn ($e) => $e['seccion'] !== null)), $candidatos);
        foreach ($this->faker->randomElements($restantes, (int) round(count($this->estudiantes) * 0.02)) as $idEstudiante) {
            $jornada = $this->secciones[$this->estudiantes[$idEstudiante]['seccion']]['jornada'];
            $fecha = $this->lectivoAlAzar($jornada, "{$this->anio}-03-01", $this->hoy->subDays(10)->toDateString());
            if ($fecha === null || $fecha < $this->estudiantes[$idEstudiante]['inicio']) {
                continue;
            }

            try {
                $this->sp->retirarEstudiante($idEstudiante, $fecha, $this->faker->randomElement([
                    'Cambio de residencia',
                    'Motivos económicos',
                    'Traslado a otro establecimiento',
                    'Motivos de salud',
                ]));
                $this->estudiantes[$idEstudiante]['retirado'] = true;
            } catch (ProcedimientoException $e) {
                $this->aviso("Retiro omitido ({$this->estudiantes[$idEstudiante]['codigo']}): {$e->getMessage()}");
            }
        }
    }

    // --- Asistencia --------------------------------------------------------

    protected function generarAsistencia(): void
    {
        $this->informar('Asistencia de los días pasados (puede tardar un par de minutos)');

        $historial = DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->where('gs.Anio', $this->anio)
            ->get(['h.ID_historial', 'h.ID_estudiante', 'h.ID_gradoseccion', 'h.Fecha_inicio', 'h.Fecha_fin', 'gs.ID_jornada'])
            ->groupBy('ID_jornada');

        $hoy = $this->hoy->toDateString();
        $lector = $this->correos['lector'];

        foreach ($this->jornadas as $idJornada => $jornada) {
            $inscripciones = $historial->get($idJornada, collect());
            $inicio = CarbonImmutable::parse($jornada['Hora_inicio']);
            $tolerancia = (int) $jornada['Tolerancia_min'];
            $fin = CarbonImmutable::parse($jornada['Hora_fin']);

            foreach (array_keys($this->diasLectivos[$idJornada]) as $fecha) {
                if ($fecha >= $hoy) {
                    continue; // Hoy queda libre para registrar en vivo durante la demostración.
                }

                $diaSemana = CarbonImmutable::parse($fecha)->dayOfWeekIso;
                $diaMalo = $this->faker->boolean(4); // lluvia, bloqueos...
                $filas = [];

                foreach ($inscripciones as $h) {
                    if ($h->Fecha_inicio > $fecha || ($h->Fecha_fin !== null && $h->Fecha_fin < $fecha)) {
                        continue;
                    }

                    [$ausencia, $tarde] = match ($this->estudiantes[$h->ID_estudiante]['perfil'] ?? 'regular') {
                        'riesgo' => [0.22, 0.20],
                        'irregular' => [0.09, 0.14],
                        default => [0.03, 0.05],
                    };
                    if ($diaSemana === 1 || $diaSemana === 5) {
                        $ausencia *= 1.3;
                    }
                    if ($diaMalo) {
                        $ausencia *= 2.5;
                        $tarde *= 2;
                    }

                    $azar = mt_rand() / mt_getrandmax();
                    if ($azar < $ausencia) {
                        continue; // Lo marca Ausente el cierre del día.
                    }

                    if ($azar < $ausencia + $tarde) {
                        $hora = $inicio->addMinutes($tolerancia + 1 + (int) floor(abs($this->faker->randomFloat(2, 0, 1) ** 2) * 50))
                            ->addSeconds(mt_rand(0, 59));
                        $estado = 2;
                    } else {
                        $antes = min((int) round(abs($this->normal(15, 12))), (int) $jornada['Anticipacion_min'] - 5);
                        $hora = $inicio->subMinutes(max(0, $antes))->addSeconds(mt_rand(0, 59));
                        if ($hora->greaterThan($inicio->addMinutes($tolerancia))) {
                            $hora = $inicio->addMinutes(mt_rand(0, $tolerancia - 1));
                        }
                        $estado = 1;
                    }

                    if ($hora->greaterThanOrEqualTo($fin)) {
                        $hora = $fin->subMinutes(30);
                    }

                    $qr = $this->faker->boolean(88);
                    $filas[] = [
                        'ID_estudiante' => $h->ID_estudiante,
                        'ID_historial' => $h->ID_historial,
                        'ID_estado' => $estado,
                        'Fecha' => $fecha,
                        'Hora' => $hora->format('H:i:s'),
                        'Metodo_registro' => $qr ? 'QR' : 'Manual',
                        'Observacion' => $qr ? null : $this->faker->optional(0.3)->randomElement([
                            'Olvidó su carné', 'Carné dañado', 'Registro desde el salón', 'Lector sin conexión',
                        ]),
                        'Usuario_registro' => $qr ? $lector : $this->docenteEn($h->ID_gradoseccion, $fecha),
                        'Fecha_creacion' => "{$fecha} ".$hora->format('H:i:s'),
                    ];
                }

                DB::transaction(function () use ($filas, $idJornada, $fecha, $jornada) {
                    DB::statement("SET @asistencia_qr_contexto = 'datos_prueba'");
                    foreach (array_chunk($filas, 400) as $bloque) {
                        DB::table('Asistencia')->insert($bloque);
                    }
                    $this->cerrarDia($idJornada, $fecha, $jornada['Hora_fin']);
                    DB::statement('SET @asistencia_qr_contexto = NULL');
                });
            }
        }
    }

    /** Igual que prv_cerrar_asistencia_dia, pero con la hora real del cierre de ese día. */
    protected function cerrarDia(int $idJornada, string $fecha, string $horaFin): void
    {
        $momento = CarbonImmutable::parse("{$fecha} {$horaFin}")->addMinute()->toDateTimeString();

        $generadas = DB::affectingStatement(
            "INSERT INTO Asistencia
                 (ID_estudiante, ID_historial, ID_estado, Fecha, Hora, Metodo_registro, Observacion, Usuario_registro, Fecha_creacion)
             SELECT h.ID_estudiante, h.ID_historial, 3, ?, NULL, 'Sistema',
                    'Ausencia generada al cierre de la jornada.', 'SISTEMA', ?
               FROM Historial_estudiante h
               JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
               JOIN Estudiante e     ON e.ID_estudiante = h.ID_estudiante
              WHERE gs.ID_jornada = ? AND gs.Anio = YEAR(?)
                AND h.Fecha_inicio <= ? AND (h.Fecha_fin IS NULL OR h.Fecha_fin >= ?)
                AND e.Estado = 1
                AND NOT EXISTS (SELECT 1 FROM Asistencia a WHERE a.ID_estudiante = h.ID_estudiante AND a.Fecha = ?)",
            [$fecha, $momento, $idJornada, $fecha, $fecha, $fecha, $fecha]
        );

        DB::table('Cierre_asistencia')->insert([
            'ID_jornada' => $idJornada,
            'Fecha' => $fecha,
            'Ausencias_generadas' => $generadas,
            'Usuario_cierre' => 'SISTEMA',
            'Fecha_cierre' => $momento,
        ]);
    }

    /** Algunas asistencias corregidas: ausencias por falla del lector y tardanzas mal registradas. */
    protected function generarCorrecciones(): void
    {
        $this->informar('Correcciones de asistencia');

        $ausencias = DB::table('Asistencia as a')
            ->join('Historial_estudiante as h', 'h.ID_historial', '=', 'a.ID_historial')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->join('Jornada as j', 'j.ID_jornada', '=', 'gs.ID_jornada')
            ->where('a.ID_estado', 3)
            ->inRandomOrder($this->semilla ?? mt_rand())
            ->limit(60)
            ->get(['a.ID_asistencia', 'a.Fecha', 'j.Hora_inicio', 'j.Tolerancia_min']);

        DB::transaction(function () use ($ausencias) {
            DB::statement("SET @asistencia_qr_contexto = 'datos_prueba'");

            foreach ($ausencias as $a) {
                $inicio = CarbonImmutable::parse($a->Hora_inicio);
                $tarde = $this->faker->boolean(35);
                $hora = $tarde
                    ? $inicio->addMinutes($a->Tolerancia_min + mt_rand(2, 30))
                    : $inicio->subMinutes(mt_rand(0, 20));

                DB::table('Asistencia')->where('ID_asistencia', $a->ID_asistencia)->update([
                    'ID_estado' => $tarde ? 2 : 1,
                    'Hora' => $hora->format('H:i:s'),
                    'Metodo_registro' => 'Manual',
                    'Usuario_correccion' => $this->correos['secretaria'],
                    'Motivo_correccion' => $this->faker->randomElement([
                        'Falla del lector QR', 'El estudiante sí asistió; se verificó con el docente',
                        'Registro olvidado en el salón', 'Lector sin energía esa mañana',
                    ]),
                    'Fecha_correccion' => $this->momentoPosterior($a->Fecha, 0, 2),
                ]);
            }

            DB::statement('SET @asistencia_qr_contexto = NULL');
        });
    }

    protected function generarJustificaciones(): void
    {
        $this->informar('Justificaciones');

        $inasistencias = DB::table('Asistencia as a')
            ->join('Historial_estudiante as h', 'h.ID_historial', '=', 'a.ID_historial')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->join('Jornada as j', 'j.ID_jornada', '=', 'gs.ID_jornada')
            ->whereIn('a.ID_estado', [2, 3])
            ->whereNull('a.Usuario_correccion')
            ->orderBy('a.ID_asistencia')
            ->get(['a.ID_asistencia', 'a.ID_estado', 'a.Fecha', 'a.Metodo_registro', 'h.ID_gradoseccion', 'j.Hora_inicio']);

        $tipos = [
            'Cita médica' => ['Asistió a consulta en el centro de salud.', 'Cita con el pediatra programada con anticipación.', 'Control odontológico.'],
            'Enfermedad' => ['Presentó fiebre y malestar general.', 'Gripe con reposo indicado por el médico.', 'Dolor estomacal; se adjunta constancia.'],
            'Calamidad doméstica' => ['Fallecimiento de un familiar cercano.', 'Inundación en la vivienda por la lluvia.', 'Emergencia familiar.'],
            'Trámite personal' => ['Trámite de DPI del encargado.', 'Gestión de pasaporte.', 'Cita en el RENAP.'],
            'Transporte' => ['El bus escolar no pasó por la colonia.', 'Bloqueo en la carretera de acceso.', 'Tránsito detenido por un accidente.'],
            'Actividad deportiva' => ['Representó al colegio en el torneo intercolegial.', 'Competencia departamental de atletismo.'],
        ];

        $hoy = $this->hoy;
        $pendientesAprobacion = [];

        DB::transaction(function () use ($inasistencias, $tipos, $hoy, &$pendientesAprobacion) {
            DB::statement("SET @asistencia_qr_contexto = 'datos_prueba'");

            foreach ($inasistencias as $a) {
                if (! $this->faker->boolean($a->ID_estado === 3 ? 14 : 4)) {
                    continue;
                }

                $tipo = $a->ID_estado === 2
                    ? $this->faker->randomElement(['Cita médica', 'Transporte', 'Trámite personal'])
                    : $this->faker->randomElement(array_keys($tipos));
                $registro = CarbonImmutable::parse($this->momentoPosterior($a->Fecha, 1, 3));
                if ($registro->greaterThan(now())) {
                    continue;
                }

                $id = DB::table('Justificacion_inasistencia')->insertGetId([
                    'ID_asistencia' => $a->ID_asistencia,
                    'Tipo_justificacion' => $tipo,
                    'Descripcion' => $this->faker->randomElement($tipos[$tipo]),
                    'Usuario_solicitante' => $this->docenteEn($a->ID_gradoseccion, $a->Fecha),
                    'Fecha_registro' => $registro->toDateTimeString(),
                ]);

                // Las de la última semana quedan pendientes en la bandeja.
                if ($registro->greaterThan($hoy->subDays(7)) || $this->faker->boolean(8)) {
                    continue;
                }

                $resolucion = CarbonImmutable::parse($this->momentoPosterior($registro->toDateString(), 1, 3));
                if ($resolucion->greaterThan(now())) {
                    continue;
                }

                $aprobar = $this->faker->boolean(78);
                DB::table('Justificacion_inasistencia')->where('ID_justificacion', $id)->update([
                    'Estado_justificacion' => $aprobar ? 2 : 3,
                    'Usuario_resolucion' => $this->correos['direccion'],
                    'Fecha_resolucion' => $resolucion->toDateTimeString(),
                    'Comentario_resolucion' => $aprobar
                        ? $this->faker->optional(0.3)->randomElement(['Constancia verificada.', 'Aprobada con la constancia adjunta.'])
                        : $this->faker->randomElement(['No presentó constancia.', 'El motivo no justifica la inasistencia.', 'Se presentó fuera del plazo.']),
                ]);

                if ($aprobar) {
                    DB::table('Asistencia')->where('ID_asistencia', $a->ID_asistencia)->update([
                        'ID_estado' => 1,
                        'Hora' => $a->ID_estado === 3 ? $a->Hora_inicio : DB::raw('Hora'),
                        'Metodo_registro' => $a->Metodo_registro === 'Sistema' ? 'Manual' : $a->Metodo_registro,
                        'Usuario_correccion' => $this->correos['direccion'],
                        'Fecha_correccion' => $resolucion->toDateTimeString(),
                        'Motivo_correccion' => "Justificación aprobada #{$id} (antes: ".($a->ID_estado === 3 ? 'Ausente' : 'Tarde').')',
                    ]);
                }
            }

            DB::statement('SET @asistencia_qr_contexto = NULL');
        });
    }

    // --- Control actitudinal ----------------------------------------------

    protected function generarIncidencias(): void
    {
        $this->informar('Incidencias actitudinales');

        $categorias = DB::table('Categoria_incidencia_actitudinal')
            ->where('Estado', 1)
            ->where('Nombre_categoria', '<>', 'Corrección de incidencia')
            ->get()
            ->keyBy('Nivel_severidad');

        $descripciones = [
            'RECONOCIMIENTO' => [
                'Ayudó a un compañero con dificultades en la tarea.', 'Participación destacada en el acto cívico.',
                'Devolvió un objeto perdido a la dirección.', 'Excelente comportamiento durante la excursión.',
                'Representó a la sección en el concurso de lectura.', 'Mantuvo el aula limpia y ordenada toda la semana.',
            ],
            'MENOR' => [
                'Uso del celular durante la clase.', 'No portaba el uniforme completo.', 'Llegó sin el material de trabajo.',
                'Conversaba constantemente durante la explicación.', 'Comió dentro del salón de clases.',
                'Salió del salón sin permiso.',
            ],
            'MODERADA' => [
                'Faltó el respeto a un compañero con apodos.', 'Se negó a realizar la actividad asignada.',
                'Dañó material del aula.', 'Interrumpió la clase en repetidas ocasiones tras ser llamado al orden.',
                'Copió durante una evaluación.',
            ],
            'GRAVE' => [
                'Participó en una pelea en el patio durante el recreo.', 'Se retiró del establecimiento sin autorización.',
                'Agresión verbal a un docente.', 'Daño intencional a la propiedad del colegio.',
            ],
        ];

        $inscripciones = DB::table('Historial_estudiante as h')
            ->join('Grado_seccion as gs', 'gs.ID_gradoseccion', '=', 'h.ID_gradoseccion')
            ->where('gs.Anio', $this->anio)
            ->get(['h.ID_historial', 'h.ID_estudiante', 'h.ID_gradoseccion', 'h.Fecha_inicio', 'h.Fecha_fin', 'gs.ID_jornada']);

        $hoy = $this->hoy->toDateString();
        $solicitudes = [];

        foreach ($inscripciones as $h) {
            $perfil = $this->estudiantes[$h->ID_estudiante]['perfil'] ?? 'regular';
            $cantidad = match ($perfil) {
                'riesgo' => mt_rand(2, 6),
                'irregular' => mt_rand(0, 3),
                default => $this->faker->randomElement([0, 0, 0, 1, 1, 2]),
            };

            $dias = array_keys(array_filter(
                $this->diasLectivos[$h->ID_jornada],
                fn ($periodo, $fecha) => $fecha >= $h->Fecha_inicio && ($h->Fecha_fin === null || $fecha <= $h->Fecha_fin) && $fecha <= $hoy,
                ARRAY_FILTER_USE_BOTH
            ));
            if ($dias === []) {
                continue;
            }

            for ($i = 0; $i < $cantidad; $i++) {
                $severidad = $this->faker->randomElement(match ($perfil) {
                    'riesgo' => ['RECONOCIMIENTO', 'MENOR', 'MENOR', 'MODERADA', 'MODERADA', 'GRAVE'],
                    default => ['RECONOCIMIENTO', 'RECONOCIMIENTO', 'MENOR', 'MENOR', 'MENOR', 'MODERADA'],
                });
                $categoria = $categorias[$severidad];
                $fecha = $this->faker->randomElement($dias);
                $momento = CarbonImmutable::parse($fecha)->setTime(mt_rand(8, 16), mt_rand(0, 59), mt_rand(0, 59));
                if ($momento->greaterThan(now())) {
                    $momento = now()->toImmutable()->subMinutes(5);
                }

                $solicitudes[] = [
                    'ID_estudiante' => $h->ID_estudiante,
                    'ID_historial' => $h->ID_historial,
                    'ID_periodo' => $this->diasLectivos[$h->ID_jornada][$fecha],
                    'ID_categoria' => $categoria->ID_categoria,
                    'Puntos' => $this->puntos((float) $categoria->Puntos_min, (float) $categoria->Puntos_max, $severidad),
                    'Fecha_incidencia' => $fecha,
                    'Descripcion' => $this->faker->randomElement($descripciones[$severidad]),
                    'Usuario_solicitante' => $this->docenteEn($h->ID_gradoseccion, $fecha),
                    'Fecha_solicitud' => $momento->toDateTimeString(),
                    '_severidad' => $severidad,
                ];
            }
        }

        usort($solicitudes, fn ($a, $b) => strcmp($a['Fecha_solicitud'], $b['Fecha_solicitud']));

        // Ajusta los puntos al punteo proyectado del bimestre (como si todo se
        // aprobara): un reconocimiento no pasa de 10 y una falta no baja de 0.
        // Si el estudiante ya tiene 10, el reconocimiento se cambia por una falta menor.
        $proyectado = [];
        foreach ($solicitudes as &$s) {
            $clave = "{$s['ID_estudiante']}-{$s['ID_periodo']}";
            $actual = $proyectado[$clave] ?? 10.0;
            $severidad = $s['_severidad'];

            if ($severidad === 'RECONOCIMIENTO' && $actual > 9.75) {
                $severidad = 'MENOR';
                $s['ID_categoria'] = $categorias[$severidad]->ID_categoria;
                $s['Descripcion'] = $this->faker->randomElement($descripciones[$severidad]);
                $s['Puntos'] = $this->puntos((float) $categorias[$severidad]->Puntos_min, (float) $categorias[$severidad]->Puntos_max, $severidad);
            }

            $disponible = $severidad === 'RECONOCIMIENTO' ? 10 - $actual : $actual;
            $s['Puntos'] = max(
                (float) $categorias[$severidad]->Puntos_min,
                min($s['Puntos'], floor($disponible * 4) / 4)
            );
            $s['_tipo'] = $categorias[$severidad]->Tipo_movimiento;
            unset($s['_severidad']);

            $proyectado[$clave] = $actual + ($s['_tipo'] === 'SUMA' ? $s['Puntos'] : -$s['Puntos']);
        }
        unset($s);

        $punteos = DB::table('Actitudinal_est')->get()
            ->mapWithKeys(fn ($p) => ["{$p->ID_estudiante}-{$p->ID_periodo}" => ['id' => $p->ID_actitudinal, 'punteo' => (float) $p->Punteo_actual]])
            ->all();

        DB::transaction(function () use ($solicitudes, &$punteos) {
            DB::statement("SET @asistencia_qr_contexto = 'datos_prueba'");

            $resoluciones = [];
            foreach ($solicitudes as $s) {
                $tipo = $s['_tipo'];
                unset($s['_tipo']);
                $id = DB::table('Solicitud_actitudinal')->insertGetId($s);

                $solicitud = CarbonImmutable::parse($s['Fecha_solicitud']);
                if ($solicitud->greaterThan($this->hoy->subDays(10)) && $this->faker->boolean(70)) {
                    continue; // Pendientes recientes en la bandeja.
                }
                if ($this->faker->boolean(6)) {
                    continue;
                }

                $resolucion = $solicitud->addHours(mt_rand(2, 72));
                if ($resolucion->greaterThan(now())) {
                    continue;
                }

                $resoluciones[] = $s + ['id' => $id, 'tipo' => $tipo, 'resolucion' => $resolucion->toDateTimeString()];
            }

            usort($resoluciones, fn ($a, $b) => strcmp($a['resolucion'], $b['resolucion']));

            foreach ($resoluciones as $r) {
                $clave = "{$r['ID_estudiante']}-{$r['ID_periodo']}";
                if (! isset($punteos[$clave])) {
                    $punteos[$clave] = [
                        'id' => DB::table('Actitudinal_est')->insertGetId([
                            'ID_estudiante' => $r['ID_estudiante'], 'ID_periodo' => $r['ID_periodo'], 'Punteo_actual' => 10,
                        ]),
                        'punteo' => 10.0,
                    ];
                }

                $anterior = $punteos[$clave]['punteo'];
                $nuevo = round($anterior + ($r['tipo'] === 'SUMA' ? $r['Puntos'] : -$r['Puntos']), 2);
                $rechazar = $this->faker->boolean(10) || $nuevo > 10 || $nuevo < 0;

                $comentario = match (true) {
                    $nuevo > 10 => 'El punteo ya está completo; no se puede sumar.',
                    $nuevo < 0 => 'Los puntos exceden el punteo disponible.',
                    $rechazar => $this->faker->randomElement(['No se comprobó la falta.', 'Se resolvió con diálogo; no amerita sanción.', 'Registrada en la sección equivocada.']),
                    default => $this->faker->optional(0.25)->randomElement(['Se notificó a los padres.', 'Visto bueno de Dirección.', 'Se habló con el estudiante.']),
                };

                DB::table('Solicitud_actitudinal')->where('ID_solicitud', $r['id'])->update([
                    'Estado_solicitud' => $rechazar ? 3 : 2,
                    'Usuario_resolucion' => $this->correos['direccion'],
                    'Fecha_resolucion' => $r['resolucion'],
                    'Comentario_resolucion' => $comentario,
                ]);

                if ($rechazar) {
                    continue;
                }

                DB::table('Bitacora_actitudinal')->insert([
                    'ID_actitudinal' => $punteos[$clave]['id'],
                    'ID_solicitud' => $r['id'],
                    'Tipo_movimiento' => $r['tipo'],
                    'Puntos' => $r['Puntos'],
                    'Punteo_anterior' => $anterior,
                    'Punteo_nuevo' => $nuevo,
                    'Comentario' => $comentario ?? $r['Descripcion'],
                    'Usuario_responsable' => $this->correos['direccion'],
                    'Fecha_movimiento' => $r['resolucion'],
                ]);

                DB::table('Actitudinal_est')->where('ID_actitudinal', $punteos[$clave]['id'])->update(['Punteo_actual' => $nuevo]);
                $punteos[$clave]['punteo'] = $nuevo;
            }

            DB::statement('SET @asistencia_qr_contexto = NULL');
        });
    }

    protected function desactivarRetirados(): void
    {
        $ids = array_keys(array_filter($this->estudiantes, fn ($e) => $e['retirado'] ?? false));
        if ($ids !== []) {
            DB::table('Estudiante')->whereIn('ID_estudiante', $ids)->update(['Estado' => 2]);
        }
    }

    // --- Auxiliares -------------------------------------------------------

    protected function inicioCiclo(int $idJornada): string
    {
        return array_key_first($this->diasLectivos[$idJornada] ?? [])
            ?? collect($this->bimestres[$idJornada] ?? [])->min('inicio')
            ?? "{$this->anio}-01-12";
    }

    protected function primerLectivoDesde(int $idJornada, string $desde): ?string
    {
        foreach (array_keys($this->diasLectivos[$idJornada]) as $fecha) {
            if ($fecha >= $desde) {
                return $fecha;
            }
        }

        return null;
    }

    protected function lectivoAlAzar(int $idJornada, string $desde, string $hasta): ?string
    {
        $dias = array_values(array_filter(
            array_keys($this->diasLectivos[$idJornada]),
            fn ($fecha) => $fecha > $desde && $fecha <= $hasta
        ));

        return $dias === [] ? null : $this->faker->randomElement($dias);
    }

    /** Correo del docente guía de la sección en esa fecha. */
    protected function docenteEn(int $idSeccion, string $fecha): string
    {
        foreach ($this->docentesSeccion[$idSeccion] ?? [] as $d) {
            if ($d['inicio'] <= $fecha && ($d['fin'] === null || $d['fin'] >= $fecha)) {
                return $d['correo'];
            }
        }

        return $this->correos['secretaria'];
    }

    /** Fecha y hora de oficina entre $min y $max días después, sin pasar de ahora. */
    protected function momentoPosterior(string $fecha, int $min, int $max): string
    {
        $momento = CarbonImmutable::parse($fecha)->addDays(mt_rand($min, $max))
            ->setTime(mt_rand(7, 15), mt_rand(0, 59), mt_rand(0, 59));

        return $momento->greaterThan(now()) ? now()->subMinute()->toDateTimeString() : $momento->toDateTimeString();
    }

    protected function puntos(float $min, float $max, string $severidad): float
    {
        $techo = match ($severidad) {
            'GRAVE' => min($max, 6.0),
            'RECONOCIMIENTO' => min($max, 1.0),
            default => $max,
        };
        $pasos = (int) round(($techo - $min) / 0.25);

        return $min + 0.25 * mt_rand(0, max(0, $pasos));
    }

    protected function normal(float $media, float $desviacion): float
    {
        $u = max(mt_rand() / mt_getrandmax(), 1e-9);
        $v = mt_rand() / mt_getrandmax();

        return $media + $desviacion * sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

    protected function domingoDePascua(int $anio): CarbonImmutable
    {
        // Algoritmo de Meeus/Jones/Butcher (calendario gregoriano).
        $a = $anio % 19;
        $b = intdiv($anio, 100);
        $c = $anio % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $mes = intdiv($h + $l - 7 * $m + 114, 31);
        $dia = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($anio, $mes, $dia);
    }

    protected function sinTildes(string $texto): string
    {
        return strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    }

    protected function informar(string $texto): void
    {
        ($this->informar)($texto);
    }

    protected function aviso(string $texto): void
    {
        $this->command?->warn($texto);
    }

    protected function resumen(): void
    {
        $conteos = [
            'Secciones' => DB::table('Grado_seccion')->where('Anio', $this->anio)->count(),
            'Docentes' => DB::table('Docente_guia')->count(),
            'Estudiantes' => DB::table('Estudiante')->count(),
            'Inscripciones' => DB::table('Historial_estudiante')->count(),
            'Asistencias' => DB::table('Asistencia')->count(),
            'Cierres' => DB::table('Cierre_asistencia')->count(),
            'Justificaciones' => DB::table('Justificacion_inasistencia')->count(),
            'Incidencias' => DB::table('Solicitud_actitudinal')->count(),
            'Movimientos de punteo' => DB::table('Bitacora_actitudinal')->count(),
        ];

        foreach ($conteos as $nombre => $total) {
            $this->informar(sprintf('  %-22s %s', $nombre, number_format($total)));
        }

        $this->informar("Cuentas (clave: {$this->clave}): ".implode(', ', $this->correos).' y un usuario por docente guía.');
    }
}
