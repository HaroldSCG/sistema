<?php

namespace App\Services;

use App\Enums\Rol;
use App\Models\DocenteGuia;
use App\Models\User;
use App\Models\Vistas\AsignacionDocenteVista;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Único lugar que escribe en users + roles + Docente_guia (ver "Usuarios y
 * docentes" del plan). Trabaja en una transacción normal: no llama sp_*.
 *
 * $datos:
 *  - name, email, password (opcional al editar)
 *  - roles: list<string> de App\Enums\Rol
 *  - es_docente: bool
 *  - docente: [Nombre, Apellido, Codigo_docente, Telefono, Fecha_ingreso]
 */
class UsuarioDocenteService
{
    public function crear(array $datos): User
    {
        return $this->guardar(new User, $datos);
    }

    public function actualizar(User $usuario, array $datos): User
    {
        return $this->guardar($usuario, $datos);
    }

    public function guardar(User $usuario, array $datos): User
    {
        return DB::transaction(function () use ($usuario, $datos) {
            $esDocente = (bool) ($datos['es_docente'] ?? false);
            $docenteDatos = $datos['docente'] ?? [];

            $usuario->email = mb_strtolower(trim($datos['email']));
            $usuario->name = $esDocente
                ? trim($docenteDatos['Nombre']).' '.trim($docenteDatos['Apellido'])
                : trim($datos['name']);

            if (filled($datos['password'] ?? null)) {
                $usuario->password = $datos['password'];
            }

            $usuario->save();

            $this->sincronizarRoles($usuario, $datos['roles'] ?? []);
            $this->sincronizarDocente($usuario, $esDocente, $docenteDatos);

            return $usuario->refresh();
        });
    }

    /** Regla 7: sin roles y sin docente activo, el usuario no puede entrar. */
    public function quitarAcceso(User $usuario): void
    {
        $this->protegerSuperadmin($usuario, 'quitar el acceso');

        DB::transaction(function () use ($usuario) {
            $usuario->syncRoles([]);
            $this->sincronizarDocente($usuario, false, []);
        });
    }

    /** Regla 8: solo se elimina quien nunca fue docente. */
    public function eliminar(User $usuario): void
    {
        $this->protegerSuperadmin($usuario, 'eliminar');

        if ($usuario->docente()->exists()) {
            throw ValidationException::withMessages([
                'usuario' => 'Este usuario fue docente guía y no se puede eliminar; quítele el acceso.',
            ]);
        }

        DB::transaction(function () use ($usuario) {
            $usuario->syncRoles([]);
            $usuario->delete();
        });
    }

    /**
     * Asignaciones vigentes o programadas que se cerrarán o cancelarán al
     * desmarcar "Es docente guía" (las ejecuta el trigger trg_docente_au).
     *
     * @return Collection<int, AsignacionDocenteVista>
     */
    public function asignacionesAfectadas(User $usuario): Collection
    {
        $docente = $usuario->docente;

        if (! $docente || $docente->Estado !== 1) {
            return collect();
        }

        return AsignacionDocenteVista::query()
            ->where('ID_docente', $docente->ID_docente)
            ->whereIn('ID_estado_actual', [1, 3])
            ->orderBy('Fecha_inicio')
            ->get();
    }

    protected function sincronizarRoles(User $usuario, array $roles): void
    {
        $roles = array_values(array_intersect($roles, Rol::valores()));

        // Regla 1: el Superadmin no pierde su rol.
        if ($usuario->hasRole(Rol::Superadmin->value)) {
            $roles = array_values(array_unique([...$roles, Rol::Superadmin->value]));
        }

        $usuario->syncRoles($roles);
    }

    protected function sincronizarDocente(User $usuario, bool $esDocente, array $datos): void
    {
        $docente = DocenteGuia::query()
            ->where('ID_usuario', $usuario->id)
            ->lockForUpdate()
            ->first();

        if (! $esDocente) {
            // Regla 5: pasa a estado 2; el trigger cierra o cancela sus asignaciones.
            if ($docente && $docente->Estado === 1) {
                $docente->Estado = 2;
                $docente->save();
            }

            return;
        }

        // Reglas 3 y 4: crea, o reactiva la misma fila, y copia los datos.
        $docente ??= new DocenteGuia(['ID_usuario' => $usuario->id]);

        $docente->fill([
            'Nombre' => trim($datos['Nombre']),
            'Apellido' => trim($datos['Apellido']),
            'Codigo_docente' => trim($datos['Codigo_docente']),
            'Telefono' => filled($datos['Telefono'] ?? null) ? trim($datos['Telefono']) : null,
            'Correo' => $usuario->email,
            'Estado' => 1,
        ]);

        if (array_key_exists('Fecha_ingreso', $datos)) {
            $docente->Fecha_ingreso = $datos['Fecha_ingreso'] ?: null;
        }

        $docente->save();
    }

    protected function protegerSuperadmin(User $usuario, string $accion): void
    {
        if ($usuario->hasRole(Rol::Superadmin->value)) {
            throw ValidationException::withMessages([
                'usuario' => "No se puede {$accion} al Superadmin.",
            ]);
        }
    }
}
