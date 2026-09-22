<?php

namespace App\Filament\Resources;

use App\Enums\SystemRole;
use App\Support\Filament\RoleGate;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;

abstract class BaseResource extends Resource
{
    protected static function allowedRoles(): array
    {
        return match (static::class) {
            RoleResource::class, PermissionResource::class => [SystemRole::Superadmin->value],
            UserResource::class => [SystemRole::Superadmin->value, SystemRole::Coordinador->value],
            SystemParameterResource::class => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
            ],
            TeacherResource::class, GradeResource::class, AcademicPeriodResource::class => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
                SystemRole::PersonalAdmin->value,
            ],
            StudentResource::class, SectionResource::class, CourseResource::class, TeacherAssignmentResource::class, AttendanceResource::class, AttendanceJustificationResource::class, ObservationResource::class, IncidentResource::class => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
                SystemRole::PersonalAdmin->value,
                SystemRole::Docente->value,
            ],
            InstitutionResource::class, ShiftResource::class, AcademicLevelResource::class, AcademicCycleResource::class => [
                SystemRole::Superadmin->value,
                SystemRole::Coordinador->value,
                SystemRole::PersonalAdmin->value,
            ],
            LogbookResource::class => [SystemRole::Superadmin->value, SystemRole::Coordinador->value],
            default => [SystemRole::Superadmin->value],
        };
    }

    public static function shouldRegisterNavigation(): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }

    public static function canViewAny(): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }

    public static function canCreate(): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }

    public static function canEdit(?Model $record): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }

    public static function canDelete(?Model $record): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }

    public static function canDeleteAny(): bool
    {
        return RoleGate::allows(static::allowedRoles());
    }
}
