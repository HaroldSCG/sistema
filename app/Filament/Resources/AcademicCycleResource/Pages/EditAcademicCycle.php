<?php

namespace App\Filament\Resources\AcademicCycleResource\Pages;

use App\Filament\Resources\AcademicCycleResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditAcademicCycle extends EditRecord
{
    protected static string $resource = AcademicCycleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
