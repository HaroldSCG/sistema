<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AcademicLevelResource\Pages;
use App\Models\AcademicLevel;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
class AcademicLevelResource extends BaseResource
{
    protected static ?string $model = AcademicLevel::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Información Institucional';
    protected static ?string $navigationLabel = 'Niveles académicos';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-trending-up';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('name')->label('Nombre')->required(),
            Forms\Components\Textarea::make('description')->label('Descripción'),
            Forms\Components\Toggle::make('is_active')->label('Estado')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable(),
            Tables\Columns\IconColumn::make('is_active')->boolean(),
        ])->actions([
    EditAction::make(),
]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAcademicLevels::route('/'),
            'create' => Pages\CreateAcademicLevel::route('/create'),
            'edit' => Pages\EditAcademicLevel::route('/{record}/edit'),
        ];
    }
}
