<?php

namespace App\Services;

use App\Neo4j\Neo4jHttp;
use App\Neo4j\SincronizadorNeo4j;
use Illuminate\Support\Facades\DB;

/**
 * Consultas de neo4j_metricas.cypher para los tableros de analítica, las de
 * neo4j_graficas.cypher para las gráficas (panel diario y tableros) y las
 * opciones de sus filtros, que salen de MySQL con las mismas claves que
 * usa Neo4j.
 */
class AnaliticaService
{
    public const ARCHIVO_METRICAS = 'database/bd/neo4j/database/neo4j/neo4j_metricas.cypher';

    public const ARCHIVO_GRAFICAS = 'database/bd/neo4j/database/neo4j/neo4j_graficas.cypher';

    /** @var array<string, string>|null */
    private ?array $consultas = null;

    public function __construct(private readonly Neo4jHttp $neo4j) {}

    /**
     * Ejecuta una consulta con su único parámetro $p (claves sin valor no se
     * envían; la consulta usa entonces su valor por defecto).
     *
     * @param  array<string, mixed>  $p
     * @return list<array<string, mixed>>
     */
    public function consultar(string $consulta, array $p): array
    {
        $this->consultas ??= SincronizadorNeo4j::leerSentencias(base_path(self::ARCHIVO_METRICAS))
            + SincronizadorNeo4j::leerSentencias(base_path(self::ARCHIVO_GRAFICAS));

        return $this->neo4j->consultar($this->consultas[$consulta], ['p' => $p === [] ? (object) [] : $p]);
    }

    /** @return array<int, int> */
    public function anios(): array
    {
        return DB::table('Ciclo_escolar')->orderByDesc('Anio')->pluck('Anio', 'Anio')->all();
    }

    /** @return array<string, string> Codigo_nivel => nombre */
    public function niveles(): array
    {
        return DB::table('Nivel_academico')->orderBy('ID_nivel')->pluck('Nombre_nivel', 'Codigo_nivel')->all();
    }

    /**
     * Grados con secciones en el año, con la clave de Neo4j (PRI-5).
     *
     * @return array<string, string>
     */
    public function grados(int $anio, ?string $codigoNivel): array
    {
        return DB::table('Grado_seccion as gs')
            ->join('Nivel_academico as n', 'n.ID_nivel', '=', 'gs.ID_nivel')
            ->where('gs.Anio', $anio)
            ->when($codigoNivel, fn ($q) => $q->where('n.Codigo_nivel', $codigoNivel))
            ->groupBy('n.ID_nivel', 'n.Codigo_nivel', 'n.Nombre_nivel', 'gs.Grado')
            ->orderBy('n.ID_nivel')->orderBy('gs.Grado')
            ->selectRaw("CONCAT(n.Codigo_nivel, '-', gs.Grado) AS clave,
                CASE n.Codigo_nivel
                     WHEN 'PRE' THEN ELT(gs.Grado, 'Prekinder', 'Kinder', 'Preparatoria')
                     WHEN 'DIV' THEN CONCAT(fn_ordinal(gs.Grado + 3), ' ', n.Nombre_nivel)
                     ELSE CONCAT(fn_ordinal(gs.Grado), ' ', n.Nombre_nivel)
                END AS nombre")
            ->pluck('nombre', 'clave')
            ->all();
    }

    /**
     * Secciones del año que cumplen los demás filtros de estructura.
     *
     * @return array<int, string>
     */
    public function secciones(int $anio, ?int $idJornada, ?string $codigoNivel, ?string $claveGrado): array
    {
        return DB::table('Grado_seccion as gs')
            ->join('Nivel_academico as n', 'n.ID_nivel', '=', 'gs.ID_nivel')
            ->where('gs.Anio', $anio)
            ->when($idJornada, fn ($q) => $q->where('gs.ID_jornada', $idJornada))
            ->when($codigoNivel, fn ($q) => $q->where('n.Codigo_nivel', $codigoNivel))
            ->when($claveGrado, fn ($q) => $q->whereRaw("CONCAT(n.Codigo_nivel, '-', gs.Grado) = ?", [$claveGrado]))
            ->orderBy('gs.ID_nivel')->orderBy('gs.Grado')->orderBy('gs.Seccion')->orderBy('gs.ID_jornada')
            ->selectRaw('gs.ID_gradoseccion, fn_texto_grado_seccion(gs.ID_gradoseccion) AS texto')
            ->pluck('texto', 'ID_gradoseccion')
            ->all();
    }

    /** @return array<int, string> */
    public function buscarEstudiantes(string $texto): array
    {
        $texto = addcslashes($texto, '%_\\');

        return DB::table('Estudiante')
            ->where(fn ($q) => $q->where('Codigo_personal', 'like', "%{$texto}%")
                ->orWhereRaw("CONCAT(Nombre, ' ', Apellido) LIKE ?", ["%{$texto}%"]))
            ->orderBy('Apellido')->orderBy('Nombre')
            ->limit(50)
            ->selectRaw("ID_estudiante, CONCAT(Nombre, ' ', Apellido, ' (', Codigo_personal, ')') AS texto")
            ->pluck('texto', 'ID_estudiante')
            ->all();
    }

    public function nombreEstudiante(int $idEstudiante): ?string
    {
        return DB::table('Estudiante')->where('ID_estudiante', $idEstudiante)
            ->selectRaw("CONCAT(Nombre, ' ', Apellido, ' (', Codigo_personal, ')') AS texto")
            ->value('texto');
    }
}
