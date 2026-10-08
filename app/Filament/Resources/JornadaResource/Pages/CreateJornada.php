<?php

namespace App\Filament\Resources\JornadaResource\Pages;

use App\Filament\Resources\JornadaResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateJornada extends CreateRecord
{
    protected static string $resource = JornadaResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return JornadaResource::guardar(null, $data);
    }
}
