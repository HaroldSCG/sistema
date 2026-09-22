<?php

namespace App\Filament\Resources;

use App\Enums\SystemRole;
use App\Filament\Resources\StudentResource\Pages;
use App\Models\Student;
use App\Support\Filament\RoleGate;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;

class StudentResource extends BaseResource
{
    protected static ?string $model = Student::class;
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';
    protected static string|\UnitEnum|null $navigationGroup = 'Gestión Académica';
    protected static ?string $navigationLabel = 'Estudiantes';

    public static function shouldRegisterNavigation(): bool
    {
        return RoleGate::allows(SystemRole::values());
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')->label('Código')->required(),
            Forms\Components\TextInput::make('first_name')->label('Nombres')->required(),
            Forms\Components\TextInput::make('last_name')->label('Apellidos')->required(),
            Forms\Components\TextInput::make('dpi')->label('DPI'),
            Forms\Components\DatePicker::make('birth_date')->label('Fecha de nacimiento'),
            Forms\Components\Select::make('gender')->label('Sexo')->options(['M' => 'Masculino', 'F' => 'Femenino']),
            Forms\Components\TextInput::make('address')->label('Dirección'),
            Forms\Components\TextInput::make('phone')->label('Teléfono'),
            Forms\Components\Select::make('grade_id')->label('Grado')->relationship('grade', 'name')->searchable(),
            Forms\Components\Select::make('section_id')->label('Sección')->relationship('section', 'name')->searchable(),
            Forms\Components\Select::make('status')->label('Estado')->options(['active' => 'Activo', 'inactive' => 'Inactivo'])->default('active'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->label('Código')->searchable(),
                Tables\Columns\TextColumn::make('first_name')->label('Nombres')->searchable(),
                Tables\Columns\TextColumn::make('last_name')->label('Apellidos')->searchable(),
                Tables\Columns\TextColumn::make('grade.name')->label('Grado'),
                Tables\Columns\TextColumn::make('section.name')->label('Sección'),
                Tables\Columns\TextColumn::make('status')->badge()->label('Estado'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('grade')->relationship('grade', 'name'),
                Tables\Filters\SelectFilter::make('section')->relationship('section', 'name'),
                Tables\Filters\SelectFilter::make('status')->options(['active' => 'Activo', 'inactive' => 'Inactivo']),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\DeleteBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStudents::route('/'),
            'create' => Pages\CreateStudent::route('/create'),
            'edit' => Pages\EditStudent::route('/{record}/edit'),
        ];
    }
}
