<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\NivelAcademicoResource\Pages;
use App\Models\NivelAcademico;
use App\Support\ErroresBd;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Estructura académica > Niveles. Los 4 niveles (PRE, PRI, BAS, DIV) son
 * fijos y definen qué grados admite cada sección: solo se edita el nombre.
 */
class NivelAcademicoResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = NivelAcademico::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Estructura académica';

    protected static ?string $navigationLabel = 'Niveles';

    protected static ?string $modelLabel = 'nivel';

    protected static ?string $pluralModelLabel = 'niveles';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'niveles';

    public const GRADOS = [
        'PRE' => 'Prekinder, Kinder y Preparatoria',
        'PRI' => '1ro a 6to',
        'BAS' => '1ro a 3ro',
        'DIV' => '4to a 6to, con carrera',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('Nombre_nivel')
                ->label('Nombre')
                ->required()
                ->maxLength(30)
                ->unique(table: 'Nivel_academico', column: 'Nombre_nivel', ignoreRecord: true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('ID_nivel')
            ->paginated(false)
            ->columns([
                TextColumn::make('Codigo_nivel')->label('Código')->badge(),
                TextColumn::make('Nombre_nivel')->label('Nombre'),
                TextColumn::make('grados')
                    ->label('Grados')
                    ->state(fn (NivelAcademico $record) => self::GRADOS[$record->Codigo_nivel] ?? null),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Cambiar nombre')
                    ->using(fn (NivelAcademico $record, array $data) => ErroresBd::capturar(fn () => tap($record)->update($data))),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageNivelesAcademicos::route('/'),
        ];
    }
}
