<?php

namespace App\Filament\Auth;

use Filament\Actions\Action;
use Filament\Auth\Pages\Login;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Inicio de sesión del panel: el formulario de Filament con los textos del
 * diseño y, a la izquierda, la portada (filament.tema.portada).
 */
class Acceso extends Login
{
    protected array $extraBodyAttributes = ['class' => 'acceso'];

    public function getHeading(): string|Htmlable|null
    {
        return filled($this->userUndertakingMultiFactorAuthentication) ? parent::getHeading() : 'Acceso institucional';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return filled($this->userUndertakingMultiFactorAuthentication)
            ? parent::getSubheading()
            : 'Ingresa con las credenciales asignadas por tu institución.';
    }

    protected function getEmailFormComponent(): Component
    {
        /** @var TextInput $campo */
        $campo = parent::getEmailFormComponent();

        return $campo->label('Correo institucional')->placeholder('nombre@colegio.edu');
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var TextInput $campo */
        $campo = parent::getPasswordFormComponent();

        return $campo->label('Contraseña');
    }

    protected function getRememberFormComponent(): Component
    {
        /** @var Checkbox $campo */
        $campo = parent::getRememberFormComponent();

        return $campo->label('Recordarme');
    }

    protected function getAuthenticateFormAction(): Action
    {
        return parent::getAuthenticateFormAction()
            ->label('Entrar a Asistencia QR')
            ->icon(Heroicon::ArrowUpRight)
            ->iconPosition(IconPosition::After);
    }
}
