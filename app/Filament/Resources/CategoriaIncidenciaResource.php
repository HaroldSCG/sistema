<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\CategoriaIncidenciaResource\Pages;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Support\ErroresBd;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Control actitudinal > Categorías de incidencia. Si suma o resta lo deriva
 * la base de la severidad (Tipo_movimiento), y una categoría con
 * solicitudes ya no cambia de severidad. Se inactivan en lugar de
 * eliminarse.
 */
class CategoriaIncidenciaResource extends Resource
{
    use EtiquetasEnEspanol;

    public const SEVERIDADES = [
        'RECONOCIMIENTO' => 'Reconocimiento',
        'MENOR' => 'Menor',
        'MODERADA' => 'Moderada',
        'GRAVE' => 'Grave',
    ];

    protected static ?string $model = CategoriaIncidenciaActitudinal::class;

    protected static ?string $slug = 'categorias-incidencia';

    protected static string|\UnitEnum|null $navigationGroup = 'Control actitudinal';

    protected static ?string $navigationLabel = 'Categorías';

    protected static ?string $modelLabel = 'categoría';

    protected static ?string $pluralModelLabel = 'categorías de incidencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'Nombre_categoria';

    public static function color(string $severidad): string
    {
        return match ($severidad) {
            'RECONOCIMIENTO' => 'success',
            'MENOR' => 'info',
            'MODERADA' => 'warning',
            default => 'danger',
        };
    }

    public static function rango(CategoriaIncidenciaActitudinal $categoria): string
    {
        return $categoria->Puntos_min === $categoria->Puntos_max
            ? "{$categoria->Puntos_min} fijos"
            : "{$categoria->Puntos_min} a {$categoria->Puntos_max}";
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('Nombre_categoria')
                ->label('Nombre')
                ->required()
                ->maxLength(100)
                ->unique(table: 'Categoria_incidencia_actitudinal', column: 'Nombre_categoria', ignoreRecord: true),
            Select::make('Nivel_severidad')
                ->label('Severidad')
                ->options([
                    'RECONOCIMIENTO' => 'Reconocimiento (suma puntos)',
                    'MENOR' => 'Menor (resta puntos)',
                    'MODERADA' => 'Moderada (resta puntos)',
                    'GRAVE' => 'Grave (resta puntos)',
                ])
                ->required()
                ->disabled(fn (?CategoriaIncidenciaActitudinal $record) => (bool) $record?->solicitudes()->exists())
                ->helperText(fn (?CategoriaIncidenciaActitudinal $record) => $record?->solicitudes()->exists()
                    ? 'Ya tiene solicitudes: la severidad no se puede cambiar.'
                    : 'Reconocimiento suma puntos; las demás restan.'),
            TextInput::make('Puntos_min')
                ->label('Puntos mínimo')
                ->numeric()
                ->step(0.25)
                ->required()
                ->minValue(0.01)
                ->maxValue(10),
            TextInput::make('Puntos_max')
                ->label('Puntos máximo')
                ->numeric()
                ->step(0.25)
                ->required()
                ->minValue(0.01)
                ->maxValue(10)
                ->gte('Puntos_min')
                ->helperText('Igual al mínimo para puntos fijos.'),
            Textarea::make('Descripcion')
                ->label('Descripción')
                ->maxLength(255)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('solicitudes'))
            ->defaultSort(fn (Builder $query) => $query
                ->orderByRaw("FIELD(Nivel_severidad, 'RECONOCIMIENTO', 'MENOR', 'MODERADA', 'GRAVE')")
                ->orderBy('Nombre_categoria'))
            ->columns([
                TextColumn::make('Nombre_categoria')
                    ->label('Categoría')
                    ->description(fn (CategoriaIncidenciaActitudinal $record) => $record->Descripcion)
                    ->wrap()
                    ->searchable(),
                TextColumn::make('Nivel_severidad')
                    ->label('Severidad')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::SEVERIDADES[$state] ?? $state)
                    ->color(fn (string $state) => self::color($state)),
                TextColumn::make('Tipo_movimiento')
                    ->label('Movimiento')
                    ->formatStateUsing(fn (string $state) => $state === 'SUMA' ? 'Suma' : 'Resta'),
                TextColumn::make('Puntos_min')
                    ->label('Puntos')
                    ->state(fn (CategoriaIncidenciaActitudinal $record) => self::rango($record)),
                TextColumn::make('solicitudes_count')->label('Solicitudes'),
                TextColumn::make('Estado')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => $state === 1 ? 'Activa' : 'Inactiva')
                    ->color(fn (int $state) => $state === 1 ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('Nivel_severidad')->label('Severidad')->options(self::SEVERIDADES),
                SelectFilter::make('Estado')->options([1 => 'Activa', 2 => 'Inactiva']),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (CategoriaIncidenciaActitudinal $record, array $data) => ErroresBd::capturar(fn () => tap($record)->update($data))),
                Action::make('cambiarEstado')
                    ->label(fn (CategoriaIncidenciaActitudinal $record) => $record->Estado === 1 ? 'Inactivar' : 'Activar')
                    ->icon(fn (CategoriaIncidenciaActitudinal $record) => $record->Estado === 1 ? 'heroicon-o-pause-circle' : 'heroicon-o-play-circle')
                    ->color(fn (CategoriaIncidenciaActitudinal $record) => $record->Estado === 1 ? 'warning' : 'success')
                    ->requiresConfirmation()
                    ->modalDescription(fn (CategoriaIncidenciaActitudinal $record) => $record->Estado === 1
                        ? 'No se podrá elegir en solicitudes nuevas. Las solicitudes que ya la usan no cambian.'
                        : 'Se podrá elegir otra vez en solicitudes nuevas.')
                    ->visible(fn (CategoriaIncidenciaActitudinal $record) => static::canEdit($record))
                    ->action(function (CategoriaIncidenciaActitudinal $record) {
                        ErroresBd::capturar(fn () => $record->update(['Estado' => $record->Estado === 1 ? 2 : 1]));

                        Notification::make()
                            ->title($record->Estado === 1 ? 'Categoría activada' : 'Categoría inactivada')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCategoriasIncidencia::route('/'),
        ];
    }
}
