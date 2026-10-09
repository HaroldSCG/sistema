<?php

namespace App\Filament\Resources\JornadaResource\Pages;

use App\Filament\Resources\JornadaResource;
use App\Models\Jornada;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditJornada extends EditRecord
{
    protected static string $resource = JornadaResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Jornada $jornada */
        $jornada = $this->getRecord();
        $data['dias'] = JornadaResource::diasActivos($jornada);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Jornada $record */
        return JornadaResource::guardar($record, $data);
    }
}
