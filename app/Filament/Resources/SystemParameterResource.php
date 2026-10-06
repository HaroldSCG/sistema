<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SystemParameterResource\Pages;
use App\Models\SystemParameter;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;

class SystemParameterResource extends BaseResource
{
    protected static ?string $model = SystemParameter::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Administración';
    protected static ?string $navigationLabel = 'Parámetros';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('name')->label('Nombre')->required(),
            Forms\Components\TextInput::make('key')->label('Clave')->required(),
            Forms\Components\Textarea::make('value')->label('Valor'),
            Forms\Components\Select::make('type')->label('Tipo')->options(['text' => 'Texto', 'number' => 'Numérico', 'boolean' => 'Booleano']),
            Forms\Components\Textarea::make('description')->label('Descripción'),
            Forms\Components\Toggle::make('is_active')->label('Estado')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable(),
            Tables\Columns\TextColumn::make('key'),
            Tables\Columns\TextColumn::make('type'),
            Tables\Columns\IconColumn::make('is_active')->boolean(),
        ])->actions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSystemParameters::route('/'),
            'create' => Pages\CreateSystemParameter::route('/create'),
            'edit' => Pages\EditSystemParameter::route('/{record}/edit'),
        ];
    }
}
