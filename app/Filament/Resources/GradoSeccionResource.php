<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\GradoSeccionResource\Pages;
use App\Models\Carrera;
use App\Models\CicloEscolar;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Estructura académica > Secciones (Grado_seccion). Catálogo editable por
 * Eloquent; los triggers validan nivel, grado y carrera, y bloquean cambios
 * de estructura cuando la sección ya tiene estudiantes o docentes.
 */
class GradoSeccionResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = GradoSeccion::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Estructura académica';

    protected static ?string $navigationLabel = 'Secciones';

    protected static ?string $modelLabel = 'sección';

    protected static ?string $pluralModelLabel = 'secciones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-group';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'secciones';

    /** Grados por nivel, con el texto que usa fn_texto_grado_seccion. */
    public const GRADOS = [
        'PRE' => [1 => 'Prekinder', 2 => 'Kinder', 3 => 'Preparatoria'],
        'PRI' => [1 => '1ro', 2 => '2do', 3 => '3ro', 4 => '4to', 5 => '5to', 6 => '6to'],
        'BAS' => [1 => '1ro', 2 => '2do', 3 => '3ro'],
        'DIV' => [1 => '4to', 2 => '5to', 3 => '6to'],
    ];

    public static function codigoNivel(mixed $idNivel): ?string
    {
        return blank($idNivel) ? null : NivelAcademico::query()->whereKey($idNivel)->value('Codigo_nivel');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('Anio')
                    ->label('Año')
                    ->options(fn () => CicloEscolar::query()->orderByDesc('Anio')->pluck('Anio', 'Anio')->all())
                    ->default(fn () => CicloEscolar::query()->max('Anio'))
                    ->required(),
                Select::make('ID_jornada')
                    ->label('Jornada')
                    ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all())
                    ->required(),
                Select::make('ID_nivel')
                    ->label('Nivel')
                    ->options(fn () => NivelAcademico::query()->orderBy('ID_nivel')->pluck('Nombre_nivel', 'ID_nivel')->all())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Set $set, ?string $state) {
                        $set('Grado', null);
                        if (static::codigoNivel($state) !== 'DIV') {
                            $set('ID_carrera', null);
                        }
                    }),
                Select::make('Grado')
                    ->label('Grado')
                    ->options(fn (Get $get) => self::GRADOS[static::codigoNivel($get('ID_nivel'))] ?? [])
                    ->disabled(fn (Get $get) => blank($get('ID_nivel')))
                    ->required(),
                TextInput::make('Seccion')
                    ->label('Sección')
                    ->required()
                    ->maxLength(5)
                    ->placeholder('A')
                    ->dehydrateStateUsing(fn (?string $state) => mb_strtoupper(trim((string) $state)))
                    ->rules([
                        fn (Get $get, ?GradoSeccion $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record) {
                            $repetida = GradoSeccion::query()
                                ->where('Anio', $get('Anio'))
                                ->where('ID_nivel', $get('ID_nivel'))
                                ->where('Grado', $get('Grado'))
                                ->where('Seccion', mb_strtoupper(trim((string) $value)))
                                ->where('ID_jornada', $get('ID_jornada'))
                                ->where('ID_carrera', static::codigoNivel($get('ID_nivel')) === 'DIV' ? $get('ID_carrera') : null)
                                ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))
                                ->exists();

                            if ($repetida) {
                                $fail('Esa sección ya existe en ese año, nivel, grado, jornada y carrera.');
                            }
                        },
                    ]),
                Select::make('ID_carrera')
                    ->label('Carrera')
                    ->options(fn (?GradoSeccion $record) => Carrera::query()
                        ->where(fn ($q) => $q->where('Estado', 1)->when($record?->ID_carrera, fn ($q, $actual) => $q->orWhere('ID_carrera', $actual)))
                        ->orderBy('Nombre_carrera')
                        ->pluck('Nombre_carrera', 'ID_carrera')
                        ->all())
                    ->visible(fn (Get $get) => static::codigoNivel($get('ID_nivel')) === 'DIV')
                    ->required(fn (Get $get) => static::codigoNivel($get('ID_nivel')) === 'DIV')
                    ->helperText('Solo Diversificado lleva carrera; se ofrecen las activas.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => static::conResumen($query)->with(['jornada', 'nivel', 'carrera']))
            ->defaultSort(fn (Builder $query) => $query
                ->orderByDesc('Grado_seccion.Anio')
                ->orderBy('Grado_seccion.ID_nivel')
                ->orderBy('Grado_seccion.Grado')
                ->orderBy('Grado_seccion.Seccion'))
            ->columns([
                TextColumn::make('Texto')->label('Sección')->wrap(),
                TextColumn::make('jornada.Nombre_jornada')->label('Jornada'),
                TextColumn::make('Docente_vigente')->label('Docente vigente')->placeholder('Sin docente'),
                TextColumn::make('Inscritos_vigentes')->label('Inscritos')->numeric(),
            ])
            ->filters([
                SelectFilter::make('Anio')
                    ->label('Año')
                    ->options(fn () => CicloEscolar::query()->orderByDesc('Anio')->pluck('Anio', 'Anio')->all())
                    ->default(fn () => CicloEscolar::query()->whereKey(now()->year)->exists() ? now()->year : null),
                SelectFilter::make('ID_nivel')
                    ->label('Nivel')
                    ->relationship('nivel', 'Nombre_nivel'),
                SelectFilter::make('ID_jornada')
                    ->label('Jornada')
                    ->relationship('jornada', 'Nombre_jornada'),
                SelectFilter::make('ID_carrera')
                    ->label('Carrera')
                    ->relationship('carrera', 'Nombre_carrera'),
            ])
            ->recordActions([
                ViewAction::make()->label('Detalle'),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Agrega el texto legible, el docente con asignación activa hoy, el
     * número de estudiantes con inscripción vigente hoy y si tiene
     * dependientes (para Editar y Eliminar sin una consulta por fila).
     */
    public static function conResumen(Builder $query): Builder
    {
        return $query
            ->select('Grado_seccion.*')
            ->withExists(['historial as Con_historial', 'asignaciones as Con_asignaciones'])
            ->selectRaw('fn_texto_grado_seccion(Grado_seccion.ID_gradoseccion) AS Texto')
            ->selectSub(
                DB::table('v_asignacion_docente as v')
                    ->select('v.Docente')
                    ->whereColumn('v.ID_gradoseccion', 'Grado_seccion.ID_gradoseccion')
                    ->where('v.ID_estado_actual', 1)
                    ->limit(1),
                'Docente_vigente',
            )
            ->selectSub(
                DB::table('v_historial_estudiante as vh')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('vh.ID_gradoseccion', 'Grado_seccion.ID_gradoseccion')
                    ->where('vh.Vigente', 1),
                'Inscritos_vigentes',
            );
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGradoSecciones::route('/'),
            'create' => Pages\CreateGradoSeccion::route('/create'),
            'view' => Pages\ViewGradoSeccion::route('/{record}'),
            'edit' => Pages\EditGradoSeccion::route('/{record}/edit'),
        ];
    }
}
