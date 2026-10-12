<?php

namespace App\Models;

use App\Enums\Rol;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * El usuario con sesión, ya con su tipo. Auth::user() solo promete un
     * Authenticatable (el editor no le encuentra email ni roles) y el
     * ayudante auth() ni siquiera promete user(): úsese esto en su lugar.
     */
    public static function actual(): ?self
    {
        $usuario = Auth::user();

        return $usuario instanceof self ? $usuario : null;
    }

    /** Fila de Docente_guia de este usuario, si alguna vez fue docente. */
    public function docente(): HasOne
    {
        return $this->hasOne(DocenteGuia::class, 'ID_usuario', 'id');
    }

    public function esDocenteActivo(): bool
    {
        return $this->docente?->Estado === 1;
    }

    public function esSuperadmin(): bool
    {
        return $this->hasRole(Rol::Superadmin->value);
    }

    /** Un usuario sin roles y sin docente activo no puede entrar. */
    public function tieneAcceso(): bool
    {
        return $this->roles()->exists() || $this->esDocenteActivo();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->tieneAcceso();
    }
}
