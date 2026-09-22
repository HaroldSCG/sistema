<?php

namespace App\Support\Filament;

use App\Enums\SystemRole;
use Illuminate\Support\Facades\Auth;

class RoleGate
{
    public static function allows(array $roles): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        if (! in_array($user->role_name, SystemRole::values(), true)) {
            return false;
        }

        return in_array($user->role_name, $roles, true);
    }

    public static function allowsExcept(array $forbiddenRoles): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        return ! in_array($user->role_name, $forbiddenRoles, true);
    }
}
