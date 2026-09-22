<?php

namespace App\Filament\Widgets;

use App\Models\Observation;
use Filament\Tables;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class RecentStudentObservations extends TableWidget
{
    protected static ?string $heading = 'Estudiantes con observaciones recientes';

    protected function getTableQuery(): Builder
    {
        return Observation::query()->latest('date')->limit(10);
    }

    protected function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('student.first_name')->label('Estudiante'),
            Tables\Columns\TextColumn::make('type')->label('Tipo'),
            Tables\Columns\TextColumn::make('status')->label('Estado')->badge(),
            Tables\Columns\TextColumn::make('date')->label('Fecha')->date(),
        ];
    }
}
