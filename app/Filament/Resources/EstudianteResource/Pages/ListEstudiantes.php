<?php

namespace App\Filament\Resources\EstudianteResource\Pages;

use App\Filament\Pages\InscripcionMasiva;
use App\Filament\Resources\EstudianteResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEstudiantes extends ListRecords
{
    protected static string $resource = EstudianteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('masiva')
                ->label('Inscripción masiva')
                ->icon('heroicon-o-queue-list')
                ->color('gray')
                ->url(InscripcionMasiva::getUrl())
                ->visible(fn () => InscripcionMasiva::canAccess()),
        ];
    }
}
