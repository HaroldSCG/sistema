<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administración > Bitácora: una fila por movimiento, en uno de tres
// apartados (administracion, estudiantes, sistema). La escribe la app
// (App\Support\Bitacora); nadie la edita ni la borra desde la interfaz.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bitacora', function (Blueprint $table) {
            $table->id();
            $table->dateTime('fecha');
            $table->string('apartado', 20);
            $table->string('tipo', 40);
            $table->string('nivel', 10)->default('info');
            $table->string('descripcion', 255);
            $table->text('comentario')->nullable();
            $table->json('datos')->nullable();
            $table->string('usuario', 254)->nullable();
            $table->string('ip', 45)->nullable();

            $table->index(['apartado', 'fecha']);
            $table->index(['apartado', 'tipo', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitacora');
    }
};
