<?php

namespace App\Filament\Resources\EstudianteResource\Pages;

use App\Filament\Resources\EstudianteResource;
use App\Support\ErroresBd;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditEstudiante extends EditRecord
{
    protected static string $resource = EstudianteResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return ErroresBd::capturar(fn () => parent::handleRecordUpdate($record, $data));
    }

    protected function getRedirectUrl(): string
    {
        return EstudianteResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
