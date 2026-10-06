<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SectionResource\Pages;
use App\Models\Section;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteBulkAction;

class SectionResource extends BaseResource
{
    protected static ?string $model = Section::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Gestión Académica';
    protected static ?string $navigationLabel = 'Secciones';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('name')->label('Nombre')->required(),
            Forms\Components\Select::make('grade_id')->relationship('grade', 'name')->label('Grado'),
            Forms\Components\Select::make('shift_id')->relationship('shift', 'name')->label('Jornada'),
            Forms\Components\TextInput::make('capacity')->numeric()->label('Capacidad'),
            Forms\Components\Toggle::make('is_active')->label('Estado')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name'),
                Tables\Columns\TextColumn::make('grade.name')->label('Grado'),
                Tables\Columns\TextColumn::make('shift.name')->label('Jornada'),
                Tables\Columns\TextColumn::make('capacity')->label('Capacidad'),
            ])->actions([
                EditAction::make(),
            ])->bulkActions([
                DeleteBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSections::route('/'),
            'create' => Pages\CreateSection::route('/create'),
            'edit' => Pages\EditSection::route('/{record}/edit'),
        ];
    }
}
