<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AttendanceJustificationResource\Pages;
use App\Models\AttendanceJustification;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;

class AttendanceJustificationResource extends BaseResource
{
    protected static ?string $model = AttendanceJustification::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';

    protected static ?string $navigationLabel = 'Justificaciones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\Select::make('student_id')
                ->relationship('student', 'code')
                ->label('Estudiante')
                ->required(),

            Forms\Components\DatePicker::make('date')
                ->label('Fecha')
                ->required(),

            Forms\Components\TextInput::make('reason')
                ->label('Motivo')
                ->required(),

            Forms\Components\Textarea::make('description')
                ->label('Descripción'),

            Forms\Components\TextInput::make('support_document')
                ->label('Documento de respaldo'),

            Forms\Components\Select::make('status')
                ->label('Estado')
                ->options([
                    'pending' => 'Pendiente',
                    'approved' => 'Aprobada',
                    'rejected' => 'Rechazada',
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('student.code')
                    ->label('Estudiante'),

                Tables\Columns\TextColumn::make('date')
                    ->date(),

                Tables\Columns\TextColumn::make('reason')
                    ->label('Motivo'),

                Tables\Columns\TextColumn::make('status')
                    ->badge(),

                Tables\Columns\TextColumn::make('registeredBy.name')
                    ->label('Usuario'),
            ])
            ->actions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAttendanceJustifications::route('/'),
            'create' => Pages\CreateAttendanceJustification::route('/create'),
            'edit' => Pages\EditAttendanceJustification::route('/{record}/edit'),
        ];
    }
}