<?php

namespace App\Filament\Resources\CategoriaIncidenciaResource\Pages;

use App\Filament\Resources\CategoriaIncidenciaResource;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Support\ErroresBd;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCategoriasIncidencia extends ManageRecords
{
    protected static string $resource = CategoriaIncidenciaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->using(fn (array $data) => ErroresBd::capturar(fn () => CategoriaIncidenciaActitudinal::create($data))),
        ];
    }
}
