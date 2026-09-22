<?php

namespace App\Filament\Pages;

use App\Enums\SystemRole;
use App\Support\Filament\RoleGate;
use Filament\Pages\Page;

abstract class BasePage extends Page
{
    protected static function allowedRoles(): array
    {
        return match (static::class) {
            SystemConfiguration::class => [SystemRole::Superadmin->value, SystemRole::Coordinador->value],
            AttendanceManual::class, AttendanceQr::class, AttendanceHistory::class, StudentFollowUp::class, AttendanceReport::class, AcademicReport::class, DisciplinaryReport::class => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
                SystemRole::PersonalAdmin->value,
                SystemRole::Docente->value,
            ],
            InstitutionalReport::class, AdministrativeReport::class => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
                SystemRole::PersonalAdmin->value,
            ],
            default => [SystemRole::Superadmin->value],
        };
    }

    public static function shouldRegisterNavigation(): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }

    public static function canAccess(): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }
}
