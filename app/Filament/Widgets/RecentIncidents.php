<?php

namespace App\Filament\Widgets;

use App\Models\Incident;
use Filament\Tables;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class RecentIncidents extends TableWidget
{
    protected static ?string $heading = 'Incidencias recientes';

    protected function getTableQuery(): Builder
    {
        return Incident::query()->latest('date')->limit(10);
    }

    protected function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('student.first_name')->label('Estudiante'),
            Tables\Columns\TextColumn::make('type')->label('Tipo'),
            Tables\Columns\TextColumn::make('severity')->label('Gravedad')->badge(),
            Tables\Columns\TextColumn::make('date')->label('Fecha')->date(),
        ];
    }
}
