<?php

namespace App\Enums;

/**
 * Roles de gestión del plan. Docente guía no es un rol: es una condición
 * (Docente_guia.ID_usuario) que se suma a cualquier rol.
 */
enum Rol: string
{
    case Superadmin = 'Superadmin';
    case Administrador = 'Administrador';
    case Direccion = 'Dirección';
    case Secretaria = 'Secretaría';
    case LectorQr = 'Lector QR';

    /** @return list<string> */
    public static function valores(): array
    {
        return array_map(fn (self $rol) => $rol->value, self::cases());
    }

    /** @return array<string, string> */
    public static function opciones(): array
    {
        return array_combine(self::valores(), self::valores());
    }
}
