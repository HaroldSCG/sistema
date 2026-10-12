<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Vuelve a crear, con el texto actual de los scripts de database/bd/mysql:
// - v_asistencia_detalle: la subconsulta de Justificada pasó a LEFT JOIN, así
//   MySQL fusiona la vista con cada consulta en vez de materializar toda la
//   tabla Asistencia (el Registro de asistencia tardaba varios segundos).
// - sp_auditoria_consistencia: el control 22 ya no llama a una función por
//   cada asistencia.
// En una base cargada con los scripts actuales deja todo igual.
return new class extends Migration
{
    private const MODO_SCRIPTS = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    public function up(): void
    {
        // Sin las tablas de los scripts (por ejemplo, una base de pruebas vacía) no hay nada que cambiar.
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('Asistencia') || ! Schema::hasTable('Justificacion_inasistencia')
            || ! $this->existe('VIEWS', 'v_asistencia_detalle')) {
            return;
        }

        $vista = $this->bloque('7.5_vistas.sql', 'CREATE VIEW v_asistencia_detalle AS', ';');
        $procedimiento = $this->bloque('6_procedures_funciones.sql', 'CREATE PROCEDURE sp_auditoria_consistencia()', 'END$$');

        $modo = DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        DB::statement('SET SESSION sql_mode = ?', [self::MODO_SCRIPTS]);

        try {
            DB::unprepared(preg_replace('/^CREATE VIEW/', 'CREATE OR REPLACE VIEW', $vista));

            if ($this->existe('ROUTINES', 'sp_auditoria_consistencia')) {
                DB::unprepared('DROP PROCEDURE IF EXISTS sp_auditoria_consistencia');
                DB::unprepared(substr($procedimiento, 0, -2));
            }
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$modo]);
        }
    }

    public function down(): void
    {
        // Las versiones anteriores dan el mismo resultado, solo más lento.
    }

    /** Texto desde $inicio hasta $fin (incluido) en un script de database/bd/mysql. */
    private function bloque(string $archivo, string $inicio, string $fin): string
    {
        $sql = (string) file_get_contents(database_path('bd/mysql/'.$archivo));
        $desde = strpos($sql, $inicio);
        $hasta = $desde === false ? false : strpos($sql, $fin, $desde);

        if ($hasta === false) {
            throw new RuntimeException("No se encontró {$inicio} en database/bd/mysql/{$archivo}.");
        }

        return substr($sql, $desde, $hasta - $desde + strlen($fin));
    }

    private function existe(string $tabla, string $nombre): bool
    {
        $columna = $tabla === 'ROUTINES' ? 'ROUTINE_NAME' : 'TABLE_NAME';
        $esquema = $tabla === 'ROUTINES' ? 'ROUTINE_SCHEMA' : 'TABLE_SCHEMA';

        return DB::table("information_schema.{$tabla}")
            ->whereRaw("{$esquema} = DATABASE()")
            ->where($columna, $nombre)
            ->exists();
    }
};
