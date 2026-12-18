<?php

namespace App\Services;

use App\Enums\Rol;
use App\Enums\TipoBitacora;
use App\Models\DocenteGuia;
use App\Models\User;
use App\Models\Vistas\AsignacionDocenteVista;
use App\Support\Bitacora;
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
        $antes = $usuario->exists ? $this->foto($usuario) : null;

        $guardado = DB::transaction(function () use ($usuario, $datos) {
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

        $this->anotarGuardado($guardado, $antes, filled($datos['password'] ?? null));

        return $guardado;
    }

    /** Regla 7: sin roles y sin docente activo, el usuario no puede entrar. */
    public function quitarAcceso(User $usuario): void
    {
        $this->protegerSuperadmin($usuario, 'quitar el acceso');
        $antes = $this->foto($usuario);

        DB::transaction(function () use ($usuario) {
            $usuario->syncRoles([]);
            $this->sincronizarDocente($usuario, false, []);
        });

        Bitacora::registrar(TipoBitacora::UsuarioDesactivado, "Se quitó el acceso a {$usuario->name}", [
            'Usuario' => "{$usuario->name} ({$usuario->email})",
            'Roles que tenía' => $antes['roles'] ?: 'Ninguno',
            'Era docente guía' => $antes['docente'],
            $antes['docente'] ? 'Sus asignaciones vigentes se cerraron y las programadas se cancelaron.' : null,
        ], ['user_id' => $usuario->id, 'roles' => $this->listaRoles($antes['roles']), 'docente' => $antes['docente']]);
    }

    /**
     * Devuelve el acceso a quien se le quitó: los roles indicados y, si
     * alguna vez fue docente, su misma fila de Docente_guia (Estado 1).
     *
     * @param  list<string>  $roles
     */
    public function reactivarAcceso(User $usuario, array $roles, bool $esDocente): void
    {
        $roles = array_values(array_intersect($roles, Rol::valores()));
        $docente = $usuario->docente()->first();
        $esDocente = $esDocente && $docente !== null;

        if ($roles === [] && ! $esDocente) {
            throw ValidationException::withMessages([
                'roles' => 'Elija al menos un rol o márquelo como docente guía para que pueda entrar.',
            ]);
        }

        if (in_array(Rol::Superadmin->value, $roles, true)) {
            throw ValidationException::withMessages([
                'roles' => 'El rol Superadmin no se da al reactivar un usuario.',
            ]);
        }

        if (in_array(Rol::LectorQr->value, $roles, true) && (count($roles) > 1 || $esDocente)) {
            throw ValidationException::withMessages([
                'roles' => 'Lector QR es una cuenta técnica: no se combina con otros roles ni con la condición de docente.',
            ]);
        }

        $antes = $this->foto($usuario);

        DB::transaction(function () use ($usuario, $roles, $esDocente, $docente) {
            $this->sincronizarRoles($usuario, $roles);

            if ($esDocente) {
                $this->sincronizarDocente($usuario, true, [
                    'Nombre' => $docente->Nombre,
                    'Apellido' => $docente->Apellido,
                    'Codigo_docente' => $docente->Codigo_docente,
                    'Telefono' => $docente->Telefono,
                ]);
            }
        });

        $despues = $this->foto($usuario->refresh());

        Bitacora::registrar(TipoBitacora::UsuarioReactivado, "Se reactivó el acceso de {$usuario->name}", [
            'Usuario' => "{$usuario->name} ({$usuario->email})",
            'Roles' => $despues['roles'] ?: 'Ninguno',
            'Docente guía' => $despues['docente'],
            $antes['roles'] !== '' || $antes['docente'] ? 'Ya tenía acceso antes de reactivarlo.' : null,
        ], ['user_id' => $usuario->id]);
    }

    /**
     * Lo que tenía el usuario antes de que se le quitara el acceso (según la
     * última fila de la bitácora), para proponerlo al reactivarlo.
     *
     * @return array{roles: list<string>, es_docente: bool}
     */
    public function accesoAnterior(User $usuario): array
    {
        $fila = DB::table('bitacora')
            ->where('tipo', TipoBitacora::UsuarioDesactivado->value)
            ->where('datos->user_id', $usuario->id)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->first(['datos', 'comentario']);

        $datos = $fila?->datos ? (json_decode($fila->datos, true) ?: []) : [];
        $roles = $datos['roles'] ?? null;

        // Filas anteriores a este cambio: los roles vienen en el comentario.
        if (! is_array($roles) && $fila?->comentario && preg_match('/^Roles que tenía: (.+)$/mu', $fila->comentario, $m)) {
            $roles = $this->listaRoles($m[1]);
        }

        $roles = array_values(array_intersect((array) $roles, Rol::valores()));
        $roles = array_values(array_diff($roles, [Rol::Superadmin->value]));

        return [
            'roles' => $roles,
            'es_docente' => (bool) ($datos['docente'] ?? $usuario->docente()->exists()),
        ];
    }

    /** @return list<string> */
    protected function listaRoles(string $texto): array
    {
        return array_values(array_intersect(array_map('trim', explode(',', $texto)), Rol::valores()));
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

        $antes = $this->foto($usuario);

        DB::transaction(function () use ($usuario) {
            $usuario->syncRoles([]);
            $usuario->delete();
        });

        Bitacora::registrar(TipoBitacora::UsuarioEliminado, "Se eliminó el usuario {$usuario->name} ({$usuario->email})", [
            'Usuario' => "{$usuario->name} ({$usuario->email})",
            'Roles que tenía' => $antes['roles'] ?: 'Ninguno',
        ], ['user_id' => $usuario->id]);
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

    /** Lo que la bitácora compara de un usuario. */
    protected function foto(User $usuario): array
    {
        $docente = $usuario->docente()->first();
        $roles = $usuario->roles()->pluck('name')->sort()->values()->all();

        return [
            'name' => $usuario->name,
            'email' => $usuario->email,
            'roles' => implode(', ', $roles),
            'docente' => $docente?->Estado === 1,
            'Codigo_docente' => $docente?->Estado === 1 ? $docente->Codigo_docente : null,
            'Telefono' => $docente?->Estado === 1 ? $docente->Telefono : null,
            'Fecha_ingreso' => $docente?->Estado === 1 ? $docente->Fecha_ingreso?->format('d/m/Y') : null,
        ];
    }

    /** @param  array<string, mixed>|null  $antes  null si el usuario es nuevo */
    protected function anotarGuardado(User $usuario, ?array $antes, bool $cambioClave): void
    {
        $despues = $this->foto($usuario);
        $quien = "{$usuario->name} ({$usuario->email})";

        if ($antes === null) {
            Bitacora::registrar(TipoBitacora::UsuarioCreado, "Se creó el usuario {$quien}", [
                'Nombre' => $usuario->name,
                'Correo' => $usuario->email,
                'Roles' => $despues['roles'] ?: 'Ninguno',
                'Docente guía' => $despues['docente'],
                'Código docente' => $despues['Codigo_docente'],
                'Teléfono' => $despues['Telefono'],
                'Fecha de ingreso' => $despues['Fecha_ingreso'],
            ], ['user_id' => $usuario->id]);

            return;
        }

        $cambios = Bitacora::cambios($antes, $despues, [
            'name' => 'Nombre',
            'email' => 'Correo',
            'roles' => 'Roles',
            'docente' => 'Docente guía',
            'Codigo_docente' => 'Código docente',
            'Telefono' => 'Teléfono',
            'Fecha_ingreso' => 'Fecha de ingreso',
        ]);

        if ($cambioClave) {
            $cambios[] = 'Contraseña: se cambió';
        }

        if ($cambios === []) {
            return;
        }

        $sinAcceso = $despues['roles'] === '' && ! $despues['docente'];
        $teniaAcceso = $antes['roles'] !== '' || $antes['docente'];

        Bitacora::registrar(
            $sinAcceso && $teniaAcceso ? TipoBitacora::UsuarioDesactivado : TipoBitacora::UsuarioEditado,
            ($sinAcceso && $teniaAcceso ? 'Se quitó el acceso a ' : 'Se modificó el usuario ').$usuario->name,
            [
                'Usuario' => $quien,
                'Cambios' => $cambios,
                $antes['docente'] && ! $despues['docente'] ? 'Dejó de ser docente guía: sus asignaciones vigentes se cerraron y las programadas se cancelaron.' : null,
            ],
            $sinAcceso && $teniaAcceso
                ? ['user_id' => $usuario->id, 'roles' => $this->listaRoles($antes['roles']), 'docente' => $antes['docente']]
                : ['user_id' => $usuario->id],
        );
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
