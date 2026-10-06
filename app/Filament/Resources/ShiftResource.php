<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShiftResource\Pages;
use App\Models\Shift;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
class ShiftResource extends BaseResource
{
    protected static ?string $model = Shift::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Información Institucional';
    protected static ?string $navigationLabel = 'Jornadas';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sun';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('name')->label('Nombre')->required(),
            Forms\Components\TextInput::make('starts_at')->label('Inicio'),
            Forms\Components\TextInput::make('ends_at')->label('Fin'),
            Forms\Components\Toggle::make('is_active')->label('Estado')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable(),
            Tables\Columns\TextColumn::make('starts_at')->label('Inicio'),
            Tables\Columns\TextColumn::make('ends_at')->label('Fin'),
        ])->actions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShifts::route('/'),
            'create' => Pages\CreateShift::route('/create'),
            'edit' => Pages\EditShift::route('/{record}/edit'),
        ];
    }
}
