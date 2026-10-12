<?php

namespace Database\Seeders;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Roles del plan y la cuenta Superadmin. Los datos académicos (niveles,
     * jornadas, estados) vienen de los scripts de database/bd/mysql.
     */
    public function run(): void
    {
        $this->call(RolesSeeder::class);

        $correo = mb_strtolower((string) config('app.superadmin.email'));
        $clave = config('app.superadmin.password');

        $superadmin = User::query()->firstWhere('email', $correo);

        if (! $superadmin) {
            if (blank($clave)) {
                throw new RuntimeException('Defina SUPERADMIN_PASSWORD en .env para crear el Superadmin.');
            }

            $superadmin = User::query()->create([
                'name' => config('app.superadmin.name'),
                'email' => $correo,
                'password' => $clave,
            ]);
        }

        $superadmin->assignRole(Rol::Superadmin->value);
    }
}
