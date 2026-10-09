<?php

namespace App\Filament\Resources\GradoSeccionResource\Pages;

use App\Filament\Resources\GradoSeccionResource;
use App\Support\ErroresBd;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditGradoSeccion extends EditRecord
{
    protected static string $resource = GradoSeccionResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return ErroresBd::capturar(fn () => parent::handleRecordUpdate($record, $data));
    }
}
