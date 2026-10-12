<?php

namespace App\Filament\Resources\GradoSeccionResource\Pages;

use App\Filament\Resources\GradoSeccionResource;
use App\Support\ErroresBd;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateGradoSeccion extends CreateRecord
{
    protected static string $resource = GradoSeccionResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return ErroresBd::capturar(fn () => parent::handleRecordCreation($data));
    }
}
