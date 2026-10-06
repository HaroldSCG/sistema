<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InstitutionResource\Pages;
use App\Models\Institution;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
class InstitutionResource extends BaseResource
{
    protected static ?string $model = Institution::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Información Institucional';
    protected static ?string $navigationLabel = 'Institución';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('name')->label('Nombre del sistema')->required(),
            Forms\Components\TextInput::make('institution_name')->label('Nombre de la institución'),
            Forms\Components\TextInput::make('email')->email()->label('Correo institucional'),
            Forms\Components\TextInput::make('phone')->label('Teléfono'),
            Forms\Components\TextInput::make('address')->label('Dirección'),
            Forms\Components\TextInput::make('current_academic_year')->label('Año académico actual'),
            Forms\Components\Toggle::make('is_active')->label('Estado')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable(),
            Tables\Columns\TextColumn::make('institution_name')->label('Institución'),
            Tables\Columns\TextColumn::make('current_academic_year')->label('Año'),
            ])->actions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInstitutions::route('/'),
            'create' => Pages\CreateInstitution::route('/create'),
            'edit' => Pages\EditInstitution::route('/{record}/edit'),
        ];
    }
}
