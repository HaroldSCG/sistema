<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ObservationResource\Pages;
use App\Models\Observation;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;

class ObservationResource extends BaseResource
{
    protected static ?string $model = Observation::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Seguimiento';
    protected static ?string $navigationLabel = 'Observaciones';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-eye';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('student_id')->relationship('student', 'first_name')->label('Estudiante')->required(),
            Forms\Components\Select::make('teacher_id')->relationship('teacher', 'first_name')->label('Docente'),
            Forms\Components\DatePicker::make('date')->label('Fecha')->required(),
            Forms\Components\TextInput::make('type')->label('Tipo de observación')->required(),
            Forms\Components\Textarea::make('description')->label('Descripción')->required(),
            Forms\Components\Select::make('status')->options(['open' => 'Abierta', 'closed' => 'Cerrada'])->label('Estado'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('student.first_name')->label('Estudiante'),
            Tables\Columns\TextColumn::make('teacher.first_name')->label('Docente'),
            Tables\Columns\TextColumn::make('date')->date(),
            Tables\Columns\TextColumn::make('type')->label('Tipo'),
            Tables\Columns\TextColumn::make('status')->badge(),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListObservations::route('/'),
            'create' => Pages\CreateObservation::route('/create'),
            'edit' => Pages\EditObservation::route('/{record}/edit'),
        ];
    }
}
