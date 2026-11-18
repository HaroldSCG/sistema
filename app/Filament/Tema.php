<?php

namespace App\Filament;

use Filament\Support\Colors\Color;

/**
 * Tema del panel. Aquí van las paletas del modo claro, que Filament usa
 * para elegir el tono de cada botón e insignia; las del modo oscuro (retro)
 * y todo el diseño están en public/css/tema/asistencia.css.
 */
class Tema
{
    public const COLORES = [
        // Verde del diseño (#4f705c en el 600).
        'primary' => [
            50 => '#f0faf3', 100 => '#e1f3e8', 200 => '#cce8d6', 300 => '#aed4bc', 400 => '#89b69a',
            500 => '#669278', 600 => '#4f705c', 700 => '#405d4b', 800 => '#314a3b', 900 => '#263b2f', 950 => '#14231a',
        ],
        // Grises con un toque de salvia.
        'gray' => [
            50 => '#f5f7f1', 100 => '#ebeee6', 200 => '#dbe0d5', 300 => '#c3cabe', 400 => '#9aa196',
            500 => '#767d74', 600 => '#5c625b', 700 => '#494f49', 800 => '#353a34', 900 => '#262c27', 950 => '#131714',
        ],
        'success' => [
            50 => '#ecfaf0', 100 => '#d7f4e0', 200 => '#bae8c8', 300 => '#92d3a7', 400 => '#62b380',
            500 => '#3e9461', 600 => '#2e7d4f', 700 => '#276741', 800 => '#1e5132', 900 => '#183e27', 950 => '#0b2515',
        ],
        'warning' => [
            50 => '#fdf7e4', 100 => '#fbeec9', 200 => '#fbdea0', 300 => '#f7c56d', 400 => '#eda839',
            500 => '#df911a', 600 => '#c4780b', 700 => '#a35e16', 800 => '#844a19', 900 => '#693a1a', 950 => '#45240f',
        ],
        'danger' => [
            50 => '#fff1ef', 100 => '#ffe2df', 200 => '#fdc9c3', 300 => '#f8a59b', 400 => '#e8796c',
            500 => '#d75748', 600 => '#c0392b', 700 => '#9e2e21', 800 => '#7c271c', 900 => '#63231a', 950 => '#40140e',
        ],
        'info' => [
            50 => '#f0f6ff', 100 => '#e0ecfe', 200 => '#c7dcfd', 300 => '#a2c3f5', 400 => '#749fe3',
            500 => '#4e80cd', 600 => '#3567b5', 700 => '#285497', 800 => '#21447a', 900 => '#1a355e', 950 => '#0f213e',
        ],
        // Días de suspensión disciplinaria (morado; el azul de info es el de Justificado).
        'suspendido' => Color::Purple,
    ];

    /** URL de un archivo de public/ con su fecha de cambio, para que el navegador no use una copia vieja. */
    public static function recurso(string $ruta): string
    {
        $archivo = public_path($ruta);

        return asset($ruta).(is_file($archivo) ? '?v='.filemtime($archivo) : '');
    }
}
