<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Suspensiones de estudiantes en una base ya instalada, con el texto actual
// de los scripts de database/bd/mysql:
// - Tabla Suspension_estudiante con sus restricciones, índices y triggers.
// - Estado de asistencia 4 Suspendido y los CHECK de Asistencia que lo admiten.
// - fn_suspension_en_fecha, fn_dias_lectivos_rango, sp_registrar_suspension
//   y sp_levantar_suspension.
// - El cierre del día deja Suspendido (no Ausente) a los suspendidos; el
//   registro de asistencia, la corrección y la justificación los rechazan.
// - v_asistencia_detalle deja fuera de las métricas los días Suspendido;
//   v_suspension_estudiante y v_neo4j_suspension (si están las v_neo4j_*).
// - sp_auditoria_consistencia con los controles 33 a 35.
// No modifica ninguna fila existente de Asistencia ni de otra tabla: solo
// agrega el estado 4 al catálogo. En una base cargada con los scripts
// actuales deja todo igual.
return new class extends Migration
{
    private const MODO_SCRIPTS = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /** [archivo, tipo, nombre, inicio del bloque] de las rutinas que se crean o reemplazan. */
    private const RUTINAS = [
        ['6_procedures_funciones.sql', 'FUNCTION', 'fn_suspension_en_fecha', 'CREATE FUNCTION fn_suspension_en_fecha('],
        ['6_procedures_funciones.sql', 'FUNCTION', 'fn_dias_lectivos_rango', 'CREATE FUNCTION fn_dias_lectivos_rango('],
        ['7_triggers.sql', 'PROCEDURE', 'prv_validar_asistencia', 'CREATE PROCEDURE prv_validar_asistencia('],
        ['6_procedures_funciones.sql', 'PROCEDURE', 'sp_registrar_asistencia', 'CREATE PROCEDURE sp_registrar_asistencia('],
        ['6_procedures_funciones.sql', 'PROCEDURE', 'sp_corregir_asistencia', 'CREATE PROCEDURE sp_corregir_asistencia('],
        ['6_procedures_funciones.sql', 'PROCEDURE', 'prv_cerrar_asistencia_dia', 'CREATE PROCEDURE prv_cerrar_asistencia_dia('],
        ['6_procedures_funciones.sql', 'PROCEDURE', 'sp_solicitar_justificacion', 'CREATE PROCEDURE sp_solicitar_justificacion('],
        ['6_procedures_funciones.sql', 'PROCEDURE', 'sp_auditoria_consistencia', 'CREATE PROCEDURE sp_auditoria_consistencia()'],
        ['6_procedures_funciones.sql', 'PROCEDURE', 'sp_registrar_suspension', 'CREATE PROCEDURE sp_registrar_suspension('],
        ['6_procedures_funciones.sql', 'PROCEDURE', 'sp_levantar_suspension', 'CREATE PROCEDURE sp_levantar_suspension('],
        ['7_triggers.sql', 'TRIGGER', 'trg_justificacion_bi', 'CREATE TRIGGER trg_justificacion_bi '],
        ['7_triggers.sql', 'TRIGGER', 'trg_suspension_bi', 'CREATE TRIGGER trg_suspension_bi '],
        ['7_triggers.sql', 'TRIGGER', 'trg_suspension_bu', 'CREATE TRIGGER trg_suspension_bu '],
        ['7_triggers.sql', 'TRIGGER', 'trg_suspension_bd', 'CREATE TRIGGER trg_suspension_bd '],
    ];

    public function up(): void
    {
        // Sin las tablas de los scripts (por ejemplo, una base de pruebas vacía) no hay nada que cambiar.
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('Asistencia') || ! Schema::hasTable('Estado_asistencia')
            || ! $this->existe('VIEWS', 'v_asistencia_detalle')) {
            return;
        }

        $modo = DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        DB::statement('SET SESSION sql_mode = ?', [self::MODO_SCRIPTS]);

        try {
            $this->tabla();
            $this->estadoSuspendido();

            foreach (self::RUTINAS as [$archivo, $tipo, $nombre, $inicio]) {
                DB::unprepared("DROP {$tipo} IF EXISTS {$nombre}");
                DB::unprepared(substr($this->bloque($archivo, $inicio, 'END$$'), 0, -2));
            }

            foreach (['v_asistencia_detalle', 'v_suspension_estudiante'] as $vista) {
                DB::unprepared($this->vista('7.5_vistas.sql', $vista));
            }

            // Las vistas para Neo4j se instalan aparte; si ya están, se agrega la nueva.
            if ($this->existe('VIEWS', 'v_neo4j_incidencia')) {
                DB::unprepared($this->vista('../neo4j/database/mysql/mysql_exportacion_neo4j.sql', 'v_neo4j_suspension'));
            }
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$modo]);
        }
    }

    public function down(): void
    {
        // Las suspensiones y los días Suspendido son datos: no se borran al revertir.
    }

    private function tabla(): void
    {
        if (Schema::hasTable('Suspension_estudiante')) {
            return;
        }

        DB::unprepared($this->bloque('1_2_tablas.sql', 'CREATE TABLE Suspension_estudiante (', 'COLLATE=utf8mb4_unicode_ci;'));
        DB::unprepared($this->bloque('3_constraints.sql', 'ALTER TABLE Suspension_estudiante', 'ON DELETE RESTRICT;'));
        DB::unprepared($this->bloque('4_indices.sql', 'CREATE INDEX idx_suspension_estudiante_fechas', '(ID_estudiante, Estado, Fecha_inicio, Fecha_fin);'));
        DB::unprepared($this->bloque('4_indices.sql', 'CREATE INDEX idx_suspension_periodo', '(ID_periodo, Fecha_inicio);'));
    }

    /** Estado 4 en el catálogo y CHECK de Asistencia que lo admiten. Las filas existentes ya cumplen los nuevos. */
    private function estadoSuspendido(): void
    {
        if (! DB::table('Estado_asistencia')->where('ID_estado', 4)->exists()) {
            $this->cambiarCheck('Estado_asistencia', 'chk_estado_asistencia_valores',
                "(ID_estado = 1 AND Nombre_estado = 'Presente') OR (ID_estado = 2 AND Nombre_estado = 'Tarde')"
                ." OR (ID_estado = 3 AND Nombre_estado = 'Ausente') OR (ID_estado = 4 AND Nombre_estado = 'Suspendido')");

            // El catálogo está protegido: el trigger solo acepta la escritura con el contexto marcado.
            DB::unprepared("SET @asistencia_qr_contexto = 'migracion_suspensiones';
                INSERT INTO Estado_asistencia (ID_estado, Nombre_estado) VALUES (4, 'Suspendido');
                SET @asistencia_qr_contexto = NULL;");
        }

        $this->cambiarCheck('Asistencia', 'chk_asistencia_hora',
            '(ID_estado IN (3, 4) AND Hora IS NULL) OR (ID_estado IN (1, 2) AND Hora IS NOT NULL)');
        $this->cambiarCheck('Asistencia', 'chk_asistencia_sistema', "Metodo_registro <> 'Sistema' OR ID_estado IN (3, 4)");
        $this->cambiarCheck('Asistencia', 'chk_asistencia_suspendido', "ID_estado <> 4 OR Metodo_registro = 'Sistema'");
    }

    private function cambiarCheck(string $tabla, string $nombre, string $condicion): void
    {
        $existe = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $tabla)
            ->where('CONSTRAINT_NAME', $nombre)
            ->exists();

        DB::unprepared("ALTER TABLE {$tabla} ".($existe ? "DROP CHECK {$nombre}, " : '')."ADD CONSTRAINT {$nombre} CHECK ({$condicion})");
    }

    private function vista(string $archivo, string $nombre): string
    {
        $sql = (string) file_get_contents(database_path('bd/mysql/'.$archivo));
        $patron = '/CREATE (?:OR REPLACE )?VIEW '.preg_quote($nombre, '/').' AS.*?;/s';

        if (! preg_match($patron, $sql, $m)) {
            throw new RuntimeException("No se encontró la vista {$nombre} en database/bd/mysql/{$archivo}.");
        }

        return preg_replace('/^CREATE (?:OR REPLACE )?VIEW/', 'CREATE OR REPLACE VIEW', $m[0]);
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
