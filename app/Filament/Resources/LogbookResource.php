<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LogbookResource\Pages;
use App\Models\Logbook;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;

class LogbookResource extends BaseResource
{
    protected static ?string $model = Logbook::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Administración';
    protected static ?string $navigationLabel = 'Bitácora';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')->relationship('user', 'name')->label('Usuario'),
            Forms\Components\TextInput::make('action')->label('Acción')->required(),
            Forms\Components\TextInput::make('module')->label('Módulo')->required(),
            Forms\Components\TextInput::make('affected_record')->label('Registro afectado'),
            Forms\Components\DatePicker::make('date')->label('Fecha'),
            Forms\Components\TimePicker::make('time')->label('Hora'),
            Forms\Components\TextInput::make('ip_address')->label('Dirección IP'),
            Forms\Components\Textarea::make('description')->label('Descripción'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('user.name')->label('Usuario'),
            Tables\Columns\TextColumn::make('action')->label('Acción'),
            Tables\Columns\TextColumn::make('module')->label('Módulo'),
            Tables\Columns\TextColumn::make('date')->date()->label('Fecha'),
            Tables\Columns\TextColumn::make('time')->time()->label('Hora'),
            Tables\Columns\TextColumn::make('ip_address')->label('IP'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLogbooks::route('/'),
            'create' => Pages\CreateLogbook::route('/create'),
            'edit' => Pages\EditLogbook::route('/{record}/edit'),
        ];
    }
}
