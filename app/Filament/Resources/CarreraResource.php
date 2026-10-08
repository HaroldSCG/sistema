<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\CarreraResource\Pages;
use App\Models\Carrera;
use App\Support\ErroresBd;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Estructura académica > Carreras de Diversificado. Se activan o inactivan
 * en lugar de eliminarse; una carrera inactiva no se ofrece para secciones
 * nuevas pero las existentes la conservan.
 */
class CarreraResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = Carrera::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Estructura académica';

    protected static ?string $navigationLabel = 'Carreras';

    protected static ?string $modelLabel = 'carrera';

    protected static ?string $pluralModelLabel = 'carreras';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-briefcase';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'Nombre_carrera';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('Nombre_carrera')
                ->label('Nombre')
                ->required()
                ->maxLength(60)
                ->unique(table: 'Carrera', column: 'Nombre_carrera', ignoreRecord: true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('secciones'))
            ->defaultSort('Nombre_carrera')
            ->columns([
                TextColumn::make('Nombre_carrera')->label('Carrera')->searchable()->sortable(),
                TextColumn::make('Estado')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => $state === 1 ? 'Activa' : 'Inactiva')
                    ->color(fn (int $state) => $state === 1 ? 'success' : 'gray'),
                TextColumn::make('secciones_count')->label('Secciones'),
            ])
            ->filters([
                SelectFilter::make('Estado')->options([1 => 'Activa', 2 => 'Inactiva']),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (Carrera $record, array $data) => ErroresBd::capturar(fn () => tap($record)->update($data))),
                Action::make('cambiarEstado')
                    ->label(fn (Carrera $record) => $record->Estado === 1 ? 'Inactivar' : 'Activar')
                    ->icon(fn (Carrera $record) => $record->Estado === 1 ? 'heroicon-o-pause-circle' : 'heroicon-o-play-circle')
                    ->color(fn (Carrera $record) => $record->Estado === 1 ? 'warning' : 'success')
                    ->requiresConfirmation()
                    ->modalDescription(fn (Carrera $record) => $record->Estado === 1
                        ? 'No se podrá elegir para secciones nuevas. Las secciones que ya la tienen no cambian.'
                        : 'Se podrá elegir otra vez para secciones nuevas.')
                    ->visible(fn (Carrera $record) => static::canEdit($record))
                    ->action(function (Carrera $record) {
                        ErroresBd::capturar(fn () => $record->update(['Estado' => $record->Estado === 1 ? 2 : 1]));

                        Notification::make()
                            ->title($record->Estado === 1 ? 'Carrera activada' : 'Carrera inactivada')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCarreras::route('/'),
        ];
    }
}
