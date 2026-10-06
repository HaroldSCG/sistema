<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TeacherResource\Pages;
use App\Models\Teacher;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteBulkAction;

class TeacherResource extends BaseResource
{
    protected static ?string $model = Teacher::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Gestión Académica';
    protected static ?string $navigationLabel = 'Docentes';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('code')->label('Código')->required(),
            Forms\Components\TextInput::make('first_name')->label('Nombres')->required(),
            Forms\Components\TextInput::make('last_name')->label('Apellidos')->required(),
            Forms\Components\TextInput::make('dpi')->label('DPI'),
            Forms\Components\TextInput::make('phone')->label('Teléfono'),
            Forms\Components\TextInput::make('email')->label('Correo')->email(),
            Forms\Components\TextInput::make('specialty')->label('Especialidad'),
            Forms\Components\Select::make('status')->options(['active' => 'Activo', 'inactive' => 'Inactivo'])->default('active'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->searchable(),
                Tables\Columns\TextColumn::make('first_name')->label('Nombres')->searchable(),
                Tables\Columns\TextColumn::make('last_name')->label('Apellidos')->searchable(),
                Tables\Columns\TextColumn::make('specialty')->label('Especialidad'),
                Tables\Columns\TextColumn::make('status')->badge(),
            ])
            ->actions([EditAction::make()])
            ->bulkActions([DeleteBulkAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTeachers::route('/'),
            'create' => Pages\CreateTeacher::route('/create'),
            'edit' => Pages\EditTeacher::route('/{record}/edit'),
        ];
    }
}
