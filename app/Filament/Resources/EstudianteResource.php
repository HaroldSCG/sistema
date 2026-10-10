<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\EstudianteResource\AccionesMatricula;
use App\Filament\Resources\EstudianteResource\Pages;
use App\Models\Estudiante;
use App\Models\User;
use App\Services\SeccionesService;
use App\Support\Alcance;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Estudiantes: listado, datos y ficha. La matrícula (inscribir, trasladar,
 * retirar) va por sp_*; el docente guía solo ve a los estudiantes
 * inscritos hoy en sus secciones.
 */
class EstudianteResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = Estudiante::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Personas';

    protected static ?string $navigationLabel = 'Estudiantes';

    protected static ?string $modelLabel = 'estudiante';

    protected static ?string $pluralModelLabel = 'estudiantes';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'Codigo_personal';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('Codigo_personal')
                    ->label('Código personal')
                    ->helperText('Es también el contenido de su código QR.')
                    ->required()
                    ->maxLength(20)
                    ->unique(table: 'Estudiante', column: 'Codigo_personal', ignoreRecord: true)
                    ->columnSpanFull(),
                TextInput::make('Nombre')
                    ->label('Nombre')
                    ->required()
                    ->maxLength(50),
                TextInput::make('Apellido')
                    ->label('Apellido')
                    ->required()
                    ->maxLength(50),
            ]);
    }

    /**
     * Agrega la sección y jornada vigentes hoy y si tiene una inscripción
     * abierta (sin fecha de fin, de este año o posterior).
     */
    public static function conMatricula(Builder $query): Builder
    {
        $vigente = fn (string $columna) => DB::table('v_historial_estudiante as vh')
            ->select("vh.{$columna}")
            ->whereColumn('vh.ID_estudiante', 'Estudiante.ID_estudiante')
            ->where('vh.Vigente', 1)
            ->orderByDesc('vh.Fecha_inicio')
            ->limit(1);

        return $query
            ->select('Estudiante.*')
            ->selectSub($vigente('Grado_seccion_texto'), 'Seccion_vigente')
            ->selectSub($vigente('Nombre_jornada'), 'Jornada_vigente')
            ->selectSub($vigente('ID_gradoseccion'), 'ID_gradoseccion_vigente')
            ->selectRaw('EXISTS (SELECT 1 FROM Historial_estudiante h JOIN Grado_seccion gs ON gs.ID_gradoseccion = h.ID_gradoseccion
                          WHERE h.ID_estudiante = Estudiante.ID_estudiante AND h.Fecha_fin IS NULL AND gs.Anio >= YEAR(fn_hoy())) AS Abierta');
    }

    /** El docente guía sin rol de gestión solo ve sus secciones. */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $usuario = User::actual();

        if (Alcance::veTodo($usuario)) {
            return $query;
        }

        return $query->whereIn('Estudiante.ID_estudiante', DB::table('v_historial_estudiante')
            ->select('ID_estudiante')
            ->where('Vigente', 1)
            ->whereIn('ID_gradoseccion', Alcance::seccionesDocente($usuario) ?: [0]));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => static::conMatricula($query))
            ->defaultSort(fn (Builder $query) => $query->orderBy('Estudiante.Apellido')->orderBy('Estudiante.Nombre'))
            ->columns([
                TextColumn::make('Codigo_personal')->label('Código')->searchable()->sortable(),
                TextColumn::make('Apellido')
                    ->label('Estudiante')
                    ->formatStateUsing(fn (Estudiante $record) => "{$record->Apellido}, {$record->Nombre}")
                    ->searchable(['Apellido', 'Nombre'])
                    ->sortable(['Apellido', 'Nombre']),
                TextColumn::make('Estado')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => $state === 1 ? 'Activo' : 'Inactivo')
                    ->color(fn (int $state) => $state === 1 ? 'success' : 'gray'),
                TextColumn::make('Seccion_vigente')->label('Sección vigente')->placeholder('Sin inscripción')->wrap(),
                TextColumn::make('Jornada_vigente')->label('Jornada')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('Estado')->options([1 => 'Activo', 2 => 'Inactivo'])->default(1),
                SelectFilter::make('seccion')
                    ->label('Sección vigente')
                    ->options(fn () => Alcance::veTodo(User::actual())
                        ? app(SeccionesService::class)->opciones((int) now()->year)
                        : array_intersect_key(
                            app(SeccionesService::class)->opciones((int) now()->year),
                            array_flip(Alcance::seccionesDocente(User::actual())),
                        ))
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $seccion) => $q->whereIn(
                        'Estudiante.ID_estudiante',
                        DB::table('v_historial_estudiante')->select('ID_estudiante')->where('Vigente', 1)->where('ID_gradoseccion', $seccion),
                    ))),
                TernaryFilter::make('inscrito')
                    ->label('Inscripción vigente')
                    ->trueLabel('Con inscripción')
                    ->falseLabel('Sin inscripción')
                    ->queries(
                        true: fn (Builder $q) => $q->whereIn('Estudiante.ID_estudiante', DB::table('v_historial_estudiante')->select('ID_estudiante')->where('Vigente', 1)),
                        false: fn (Builder $q) => $q->whereNotIn('Estudiante.ID_estudiante', DB::table('v_historial_estudiante')->select('ID_estudiante')->where('Vigente', 1)),
                    ),
            ])
            ->recordActions([
                ViewAction::make()->label('Ficha'),
                ActionGroup::make([
                    EditAction::make()->label('Editar datos'),
                    ...AccionesMatricula::todas(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEstudiantes::route('/'),
            'create' => Pages\CreateEstudiante::route('/create'),
            'view' => Pages\ViewEstudiante::route('/{record}'),
            'edit' => Pages\EditEstudiante::route('/{record}/edit'),
        ];
    }
}
