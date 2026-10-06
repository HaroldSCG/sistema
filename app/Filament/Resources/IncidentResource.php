<?php

namespace App\Filament\Resources;

use App\Filament\Resources\IncidentResource\Pages;
use App\Models\Incident;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
class IncidentResource extends BaseResource
{
    protected static ?string $model = Incident::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Seguimiento';
    protected static ?string $navigationLabel = 'Incidencias';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-circle';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\Select::make('student_id')->relationship('student', 'code')->label('Estudiante')->required(),
            Forms\Components\Select::make('teacher_id')->relationship('teacher', 'code')->label('Docente'),
            Forms\Components\DatePicker::make('date')->label('Fecha')->required(),
            Forms\Components\TextInput::make('type')->label('Tipo de incidencia')->required(),
            Forms\Components\Textarea::make('description')->label('Descripción')->required(),
            Forms\Components\Select::make('severity')->label('Gravedad')->options(['baja' => 'Baja', 'media' => 'Media', 'alta' => 'Alta']),
            Forms\Components\Select::make('status')->label('Estado')->options(['open' => 'Abierta', 'closed' => 'Cerrada']),
            Forms\Components\Textarea::make('observations')->label('Observaciones'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('student.code')->label('Estudiante'),
            Tables\Columns\TextColumn::make('date')->date(),
            Tables\Columns\TextColumn::make('type')->label('Tipo'),
            Tables\Columns\TextColumn::make('severity')->badge()->label('Gravedad'),
            Tables\Columns\TextColumn::make('status')->badge()->label('Estado'),
              ])->actions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIncidents::route('/'),
            'create' => Pages\CreateIncident::route('/create'),
            'edit' => Pages\EditIncident::route('/{record}/edit'),
        ];
    }
}
