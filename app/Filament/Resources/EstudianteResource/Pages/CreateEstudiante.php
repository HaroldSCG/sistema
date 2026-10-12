<?php

namespace App\Filament\Resources\EstudianteResource\Pages;

use App\Filament\Resources\EstudianteResource;
use App\Support\ErroresBd;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateEstudiante extends CreateRecord
{
    protected static string $resource = EstudianteResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return ErroresBd::capturar(fn () => parent::handleRecordCreation($data));
    }

    /** Recién creado se abre su ficha, donde se inscribe. */
    protected function getRedirectUrl(): string
    {
        return EstudianteResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
