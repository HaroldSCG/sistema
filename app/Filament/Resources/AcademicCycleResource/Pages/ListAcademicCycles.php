<?php

namespace App\Filament\Resources\AcademicCycleResource\Pages;

use App\Filament\Resources\AcademicCycleResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAcademicCycles extends ListRecords
{
    protected static string $resource = AcademicCycleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
