<?php

namespace App\Services;

use App\Models\Carrera;
use App\Models\GradoSeccion;
use App\Support\ErroresBd;
use Illuminate\Support\Facades\DB;

/**
 * Operaciones sobre Grado_seccion que no son un simple formulario. Es un
 * catálogo, así que se escribe por Eloquent en una transacción normal; los
 * triggers validan nivel, grado y carrera.
 */
class SeccionesService
{
    /**
     * Secciones para un selector, con el texto de fn_texto_grado_seccion y
     * la jornada (la misma sección puede existir en dos jornadas). Sin año:
     * las de este año en adelante.
     *
     * @return array<int, string>
     */
    public function opciones(?int $anio = null, ?int $excluir = null, ?int $jornada = null): array
    {
        return DB::table('Grado_seccion as gs')
            ->join('Jornada as j', 'j.ID_jornada', '=', 'gs.ID_jornada')
            ->when($anio, fn ($q) => $q->where('gs.Anio', $anio), fn ($q) => $q->where('gs.Anio', '>=', now()->year))
            ->when($excluir, fn ($q) => $q->where('gs.ID_gradoseccion', '<>', $excluir))
            ->when($jornada, fn ($q) => $q->where('gs.ID_jornada', $jornada))
            ->orderBy('gs.Anio')->orderBy('gs.ID_nivel')->orderBy('gs.Grado')->orderBy('gs.Seccion')->orderBy('gs.ID_jornada')
            ->selectRaw("gs.ID_gradoseccion, CONCAT(fn_texto_grado_seccion(gs.ID_gradoseccion), ' · ', j.Nombre_jornada) AS Texto")
            ->pluck('Texto', 'ID_gradoseccion')
            ->all();
    }

    /**
     * Texto de fn_texto_grado_seccion para listas largas: lee todas las
     * secciones una sola vez por petición, porque llamar a la función por
     * cada fila antes de ordenar y paginar cuesta segundos.
     */
    public static function texto(int $idSeccion): ?string
    {
        $textos = once(fn () => DB::table('Grado_seccion')
            ->selectRaw('ID_gradoseccion, fn_texto_grado_seccion(ID_gradoseccion) AS Texto')
            ->pluck('Texto', 'ID_gradoseccion')
            ->all());

        // Una sección creada después de leerlas en esta misma petición.
        return $textos[$idSeccion] ?? DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$idSeccion])?->t;
    }

    /**
     * Jornadas que tienen secciones de este año en adelante.
     *
     * @return array<int, string>
     */
    public function jornadasConSecciones(): array
    {
        return DB::table('Jornada as j')
            ->whereExists(fn ($q) => $q->from('Grado_seccion as gs')
                ->whereColumn('gs.ID_jornada', 'j.ID_jornada')
                ->where('gs.Anio', '>=', now()->year))
            ->orderBy('j.ID_jornada')
            ->pluck('j.Nombre_jornada', 'j.ID_jornada')
            ->all();
    }

    /** Con estudiantes o docentes, la estructura de la sección queda fija. */
    public static function tieneDependientes(GradoSeccion $seccion): bool
    {
        // La lista de secciones ya los trae (GradoSeccionResource::conResumen).
        if (array_key_exists('Con_historial', $seccion->getAttributes())) {
            return (bool) $seccion->Con_historial || (bool) $seccion->Con_asignaciones;
        }

        return $seccion->historial()->exists() || $seccion->asignaciones()->exists();
    }

    /**
     * Copia la estructura de secciones de un año a otro: mismas
     * combinaciones de nivel, grado, sección, jornada y carrera. No copia
     * docentes ni estudiantes. Omite las que ya existen en el destino y las
     * de carreras inactivas.
     *
     * @return array{creadas: int, existentes: int, carrera_inactiva: int}
     */
    public function copiarAlAnio(int $origen, int $destino): array
    {
        $resultado = ['creadas' => 0, 'existentes' => 0, 'carrera_inactiva' => 0];

        $carrerasInactivas = Carrera::query()->where('Estado', '<>', 1)->pluck('ID_carrera')->all();

        ErroresBd::capturar(fn () => DB::transaction(function () use ($origen, $destino, $carrerasInactivas, &$resultado) {
            $secciones = GradoSeccion::query()
                ->where('Anio', $origen)
                ->orderBy('ID_nivel')->orderBy('Grado')->orderBy('Seccion')
                ->get(['ID_nivel', 'Grado', 'Seccion', 'ID_jornada', 'ID_carrera']);

            foreach ($secciones as $seccion) {
                if ($seccion->ID_carrera !== null && in_array($seccion->ID_carrera, $carrerasInactivas)) {
                    $resultado['carrera_inactiva']++;

                    continue;
                }

                $copia = GradoSeccion::query()->firstOrCreate([
                    'Anio' => $destino,
                    'ID_nivel' => $seccion->ID_nivel,
                    'Grado' => $seccion->Grado,
                    'Seccion' => $seccion->Seccion,
                    'ID_jornada' => $seccion->ID_jornada,
                    'ID_carrera' => $seccion->ID_carrera,
                ]);

                $copia->wasRecentlyCreated ? $resultado['creadas']++ : $resultado['existentes']++;
            }
        }));

        return $resultado;
    }
}
