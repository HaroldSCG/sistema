<?php

namespace App\Filament\Resources\AttendanceJustificationResource\Pages;

use App\Filament\Resources\AttendanceJustificationResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAttendanceJustification extends CreateRecord
{
    protected static string $resource = AttendanceJustificationResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['registered_by'] = auth()->id();

        return $data;
    }
}
