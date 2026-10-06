<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AcademicCycleResource\Pages;
use App\Models\AcademicCycle;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;

class AcademicCycleResource extends BaseResource
{
    protected static ?string $model = AcademicCycle::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Información Institucional';
    protected static ?string $navigationLabel = 'Ciclos';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\TextInput::make('name')->label('Nombre')->required(),
            Forms\Components\TextInput::make('year')->numeric()->label('Año')->required(),
            Forms\Components\DatePicker::make('starts_at')->label('Fecha inicial'),
            Forms\Components\DatePicker::make('ends_at')->label('Fecha final'),
            Forms\Components\Toggle::make('is_active')->label('Estado')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable(),
            Tables\Columns\TextColumn::make('year'),
            Tables\Columns\TextColumn::make('starts_at')->date(),
            Tables\Columns\TextColumn::make('ends_at')->date(),
        ])->actions([
    EditAction::make(),
]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAcademicCycles::route('/'),
            'create' => Pages\CreateAcademicCycle::route('/create'),
            'edit' => Pages\EditAcademicCycle::route('/{record}/edit'),
        ];
    }
}
