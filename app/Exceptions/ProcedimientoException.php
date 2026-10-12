<?php

namespace App\Exceptions;

use Filament\Notifications\Notification;
use RuntimeException;
use Throwable;

/**
 * Error de negocio lanzado por un sp_* (SQLSTATE 45000). El mensaje es el
 * texto original del procedimiento, pensado para mostrarse al usuario.
 */
class ProcedimientoException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $procedimiento,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function notificar(): void
    {
        Notification::make()
            ->title('No se pudo completar la operación')
            ->body($this->getMessage())
            ->danger()
            ->persistent()
            ->send();
    }
}
