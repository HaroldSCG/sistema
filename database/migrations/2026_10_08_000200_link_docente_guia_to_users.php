<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Cambio de BD 7: Docente_guia.ID_usuario -> users.id con RESTRICT.
// La columna y su UNIQUE los crea el script SQL (database/bd/mysql); aquí
// solo va la FK, porque users no existe cuando corre ese script. Un usuario
// que alguna vez fue docente no se puede eliminar: se le quita el acceso.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('Docente_guia')) {
            return;
        }

        Schema::table('Docente_guia', function (Blueprint $table) {
            $table->foreign('ID_usuario', 'fk_docente_usuario')
                ->references('id')
                ->on('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('Docente_guia')) {
            return;
        }

        Schema::table('Docente_guia', function (Blueprint $table) {
            $table->dropForeign('fk_docente_usuario');
        });
    }
};
