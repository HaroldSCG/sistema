<?php

namespace App\Enums;

/** Los tres apartados de Administración > Bitácora. */
enum ApartadoBitacora: string
{
    case Administracion = 'administracion';
    case Estudiantes = 'estudiantes';
    case Sistema = 'sistema';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Administracion => 'Administración y docentes',
            self::Estudiantes => 'Estudiantes',
            self::Sistema => 'Sistema',
        };
    }

    public function icono(): string
    {
        return match ($this) {
            self::Administracion => 'heroicon-o-briefcase',
            self::Estudiantes => 'heroicon-o-academic-cap',
            self::Sistema => 'heroicon-o-cpu-chip',
        };
    }

    /** @return list<TipoBitacora> */
    public function tipos(): array
    {
        return array_values(array_filter(TipoBitacora::cases(), fn (TipoBitacora $tipo) => $tipo->apartado() === $this));
    }
}
