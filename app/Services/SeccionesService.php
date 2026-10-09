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
     * Secciones para un selector, con el texto de fn_texto_grado_seccion.
     * Sin año: las de este año en adelante.
     *
     * @return array<int, string>
     */
    public function opciones(?int $anio = null, ?int $excluir = null): array
    {
        return DB::table('Grado_seccion')
            ->when($anio, fn ($q) => $q->where('Anio', $anio), fn ($q) => $q->where('Anio', '>=', now()->year))
            ->when($excluir, fn ($q) => $q->where('ID_gradoseccion', '<>', $excluir))
            ->orderBy('Anio')->orderBy('ID_nivel')->orderBy('Grado')->orderBy('Seccion')->orderBy('ID_jornada')
            ->selectRaw('ID_gradoseccion, fn_texto_grado_seccion(ID_gradoseccion) AS Texto')
            ->pluck('Texto', 'ID_gradoseccion')
            ->all();
    }

    /** Con estudiantes o docentes, la estructura de la sección queda fija. */
    public static function tieneDependientes(GradoSeccion $seccion): bool
    {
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
