<?php

namespace App\Filament\Resources\AttendanceJustificationResource\Pages;

use App\Filament\Resources\AttendanceJustificationResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditAttendanceJustification extends EditRecord
{
    protected static string $resource = AttendanceJustificationResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['registered_by'] = $this->record->registered_by ?? auth()->id();

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
