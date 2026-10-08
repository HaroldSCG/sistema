<?php

namespace App\Filament\Resources\DocenteGuiaResource\Pages;

use App\Filament\Resources\DocenteGuiaResource;
use App\Filament\Resources\UserResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListDocentesGuia extends ListRecords
{
    protected static string $resource = DocenteGuiaResource::class;

    public function getSubheading(): ?string
    {
        return 'Un docente se agrega o se desactiva desde Usuarios y roles, con la casilla "Es docente guía".';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('usuarios')
                ->label('Ir a Usuarios y roles')
                ->icon('heroicon-o-users')
                ->color('gray')
                ->url(UserResource::getUrl())
                ->visible(fn () => UserResource::canViewAny()),
        ];
    }
}
