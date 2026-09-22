<?php

namespace App\Filament\Resources\AttendanceJustificationResource\Pages;

use App\Filament\Resources\AttendanceJustificationResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAttendanceJustifications extends ListRecords
{
    protected static string $resource = AttendanceJustificationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
