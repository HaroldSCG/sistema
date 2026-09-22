<?php

namespace App\Enums;

enum SystemRole: string
{
    case Superadmin = 'Superadmin';
    case Coordinador = 'Coordinador';
    case PersonalAdmin = 'Personal_Admin';
    case Docente = 'Docente';

    public static function values(): array
    {
        return array_map(fn (self $role) => $role->value, self::cases());
    }
}
