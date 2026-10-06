<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CourseResource\Pages;
use App\Models\Course;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteBulkAction;

class CourseResource extends BaseResource
{
    protected static ?string $model = Course::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Gestión Académica';
    protected static ?string $navigationLabel = 'Cursos';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('name')->label('Nombre')->required(),
            Forms\Components\TextInput::make('code')->label('Código')->required(),
            Forms\Components\Textarea::make('description')->label('Descripción'),
            Forms\Components\TextInput::make('area')->label('Área'),
            Forms\Components\Select::make('status')->options(['active' => 'Activo', 'inactive' => 'Inactivo'])->default('active'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('code')->searchable(),
                Tables\Columns\TextColumn::make('area'),
                Tables\Columns\TextColumn::make('status')->badge(),
            ])->actions([
                EditAction::make(),
            ])->bulkActions([
                DeleteBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCourses::route('/'),
            'create' => Pages\CreateCourse::route('/create'),
            'edit' => Pages\EditCourse::route('/{record}/edit'),
        ];
    }
}
