<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Estado de las tareas automáticas de la base: el programador de eventos
 * de MySQL, los eventos ev_*, el último cierre por jornada y la última vez
 * que se ejecutó el mantenimiento desde la app.
 */
class MantenimientoService
{
    private const ULTIMO_MANUAL = 'mantenimiento.ultimo_manual';

    /**
     * Resultados ya leídos en esta instancia: la página de Mantenimiento
     * pide el mismo dato desde varias entradas al dibujarse.
     *
     * @var array<string, mixed>
     */
    private array $leidos = [];

    public function programadorEncendido(): bool
    {
        return $this->recordar(__FUNCTION__, fn () => strtoupper((string) DB::selectOne('SELECT @@event_scheduler AS e')->e) === 'ON');
    }

    /**
     * Minutos entre la zona horaria global de MySQL y UTC. Los eventos
     * (cierre y mantenimiento) escriben sus fechas con esa zona; la app usa
     * la de Guatemala, -360. Null si MySQL no puede convertir esa zona (una
     * zona con nombre sin las tablas de zonas cargadas).
     */
    public function minutosZonaEventos(): ?int
    {
        return $this->recordar(__FUNCTION__, function () {
            $minutos = DB::selectOne("SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', @@global.time_zone)) AS m")->m;

            return $minutos === null ? null : (int) $minutos;
        });
    }

    /** Desfase como texto: UTC-06:00. */
    public static function textoZona(int $minutos): string
    {
        return 'UTC'.($minutos < 0 ? '-' : '+').sprintf('%02d:%02d', intdiv(abs($minutos), 60), abs($minutos) % 60);
    }

    /**
     * Eventos de la base. El usuario de la app solo los ve si tiene el
     * permiso EVENT; sin él la lista viene vacía.
     *
     * @return list<array{Evento: string, Descripcion: ?string, Cada: string, Estado: string, Ultima: ?string}>
     */
    public function eventos(): array
    {
        $unidades = ['MINUTE' => ['minuto', 'minutos'], 'HOUR' => ['hora', 'horas'], 'DAY' => ['día', 'días']];

        return $this->recordar(__FUNCTION__, fn () => DB::table('information_schema.EVENTS')
            ->whereRaw('EVENT_SCHEMA = DATABASE()')
            ->orderBy('EVENT_NAME')
            ->get(['EVENT_NAME', 'EVENT_COMMENT', 'INTERVAL_VALUE', 'INTERVAL_FIELD', 'STATUS', 'LAST_EXECUTED'])
            ->map(function ($e) use ($unidades) {
                [$una, $varias] = $unidades[$e->INTERVAL_FIELD] ?? [strtolower((string) $e->INTERVAL_FIELD), strtolower((string) $e->INTERVAL_FIELD)];

                return [
                    'Evento' => $e->EVENT_NAME,
                    'Descripcion' => $e->EVENT_COMMENT ?: null,
                    'Cada' => (int) $e->INTERVAL_VALUE === 1 ? "Cada {$una}" : "Cada {$e->INTERVAL_VALUE} {$varias}",
                    'Estado' => $e->STATUS === 'ENABLED' ? 'Activo' : 'Desactivado',
                    'Ultima' => $e->LAST_EXECUTED,
                ];
            })
            ->all());
    }

    /**
     * Último día cerrado de cada jornada con días hábiles, y cuántos días
     * lectivos pasados del año siguen sin cierre.
     *
     * @return list<array{Nombre_jornada: string, Fecha: ?string, Fecha_cierre: ?string, Usuario_cierre: ?string, Sin_cierre: int}>
     */
    public function ultimosCierres(): array
    {
        return $this->recordar(__FUNCTION__, function () {
            $sinCierre = collect(app(AsistenciaService::class)->diasSinCierre())->countBy('ID_jornada');

            return DB::table('Jornada as j')
                ->whereExists(fn ($q) => $q->from('Jornada_dia as d')->whereColumn('d.ID_jornada', 'j.ID_jornada')->where('d.Activo', 1))
                ->leftJoin('Cierre_asistencia as c', fn ($j) => $j->on('c.ID_jornada', '=', 'j.ID_jornada')
                    ->whereRaw('c.Fecha = (SELECT MAX(c2.Fecha) FROM Cierre_asistencia c2 WHERE c2.ID_jornada = j.ID_jornada)'))
                ->orderBy('j.ID_jornada')
                ->get(['j.ID_jornada', 'j.Nombre_jornada', 'c.Fecha', 'c.Fecha_cierre', 'c.Usuario_cierre'])
                ->map(fn ($f) => [
                    'Nombre_jornada' => $f->Nombre_jornada,
                    'Fecha' => $f->Fecha,
                    'Fecha_cierre' => $f->Fecha_cierre,
                    'Usuario_cierre' => $f->Usuario_cierre,
                    'Sin_cierre' => (int) ($sinCierre[$f->ID_jornada] ?? 0),
                ])
                ->all();
        });
    }

    /**
     * sp_mantenimiento, y guarda quién lo ejecutó y qué hizo.
     *
     * @return array{Historiales_cerrados: int, Asignaciones_cerradas: int, Asignaciones_sincronizadas: int, Punteos_creados: int}
     */
    public function ejecutar(): array
    {
        $fila = app(ProcedimientosService::class)->mantenimiento()[0] ?? [];

        $resultado = [
            'Historiales_cerrados' => (int) ($fila['Historiales_cerrados'] ?? 0),
            'Asignaciones_cerradas' => (int) ($fila['Asignaciones_cerradas'] ?? 0),
            'Asignaciones_sincronizadas' => (int) ($fila['Asignaciones_sincronizadas'] ?? 0),
            'Punteos_creados' => (int) ($fila['Punteos_creados'] ?? 0),
        ];

        Cache::forever(self::ULTIMO_MANUAL, [
            'Fecha' => now()->toDateTimeString(),
            'Usuario' => User::actual()?->email,
        ] + $resultado);
        $this->leidos = [];

        return $resultado;
    }

    /** @return array{Fecha: string, Usuario: ?string, Historiales_cerrados: int, Asignaciones_cerradas: int, Asignaciones_sincronizadas: int, Punteos_creados: int}|null */
    public function ultimoManual(): ?array
    {
        return $this->recordar(__FUNCTION__, fn () => Cache::get(self::ULTIMO_MANUAL));
    }

    /** Texto corto con lo que hizo una ejecución. */
    public static function resumen(array $resultado): string
    {
        return "{$resultado['Historiales_cerrados']} inscripciones y {$resultado['Asignaciones_cerradas']} asignaciones cerradas por fin de ciclo, "
            ."{$resultado['Asignaciones_sincronizadas']} asignaciones sincronizadas y {$resultado['Punteos_creados']} punteos creados.";
    }

    private function recordar(string $clave, Closure $leer): mixed
    {
        if (! array_key_exists($clave, $this->leidos)) {
            $this->leidos[$clave] = $leer();
        }

        return $this->leidos[$clave];
    }
}
