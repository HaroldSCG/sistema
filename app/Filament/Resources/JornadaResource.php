<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\JornadaResource\Pages;
use App\Models\Jornada;
use App\Models\JornadaDia;
use App\Services\CalendarioService;
use App\Support\ErroresBd;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Calendario académico > Jornadas: horario, tolerancia, anticipación y días
 * hábiles (Jornada_dia). Una jornada nueva recibe sus filas de bimestres por
 * trigger. No se eliminan: las usan las secciones y la asistencia.
 */
class JornadaResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = Jornada::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Calendario académico';

    protected static ?string $navigationLabel = 'Jornadas';

    protected static ?string $modelLabel = 'jornada';

    protected static ?string $pluralModelLabel = 'jornadas';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'Nombre_jornada';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Horario')
                ->columns(2)
                ->columnSpanFull()
                ->components([
                    TextInput::make('Nombre_jornada')
                        ->label('Nombre')
                        ->required()
                        ->maxLength(50)
                        ->unique(table: 'Jornada', column: 'Nombre_jornada', ignoreRecord: true)
                        ->columnSpanFull(),
                    TimePicker::make('Hora_inicio')
                        ->label('Hora de inicio')
                        ->seconds(false)
                        ->required()
                        ->live(onBlur: true),
                    TimePicker::make('Hora_fin')
                        ->label('Hora de fin')
                        ->seconds(false)
                        ->required()
                        ->after('Hora_inicio')
                        ->live(onBlur: true),
                    TextInput::make('Tolerancia_min')
                        ->label('Tolerancia (minutos)')
                        ->helperText('Hasta inicio + tolerancia la llegada es Presente; después, Tarde.')
                        ->integer()
                        ->minValue(0)
                        ->maxValue(600)
                        ->default(10)
                        ->required()
                        ->live(onBlur: true),
                    TextInput::make('Anticipacion_min')
                        ->label('Anticipación (minutos)')
                        ->helperText('Cuánto antes del inicio se acepta el registro.')
                        ->integer()
                        ->minValue(0)
                        ->maxValue(600)
                        ->default(60)
                        ->required()
                        ->live(onBlur: true),
                    TextEntry::make('ventana')
                        ->label('Ventana de asistencia')
                        ->columnSpanFull()
                        ->state(function (Get $get) {
                            $ventana = app(CalendarioService::class)->ventana(
                                $get('Hora_inicio'), $get('Hora_fin'), $get('Tolerancia_min'), $get('Anticipacion_min'),
                            );

                            return $ventana
                                ? "Abre {$ventana['abre']} · Presente hasta {$ventana['presente_hasta']} · Tarde hasta antes de {$ventana['cierre']} · Cierre y ausencias a las {$ventana['cierre']}"
                                : 'Indique hora de inicio y de fin.';
                        }),
                    Callout::make('Cambiar el horario no recalcula asistencias pasadas')
                        ->warning()
                        ->description('Solo afecta los registros desde ahora. Las asistencias ya guardadas conservan su estado.')
                        ->visibleOn('edit')
                        ->columnSpanFull(),
                ]),
            Section::make('Días hábiles')
                ->columnSpanFull()
                ->components([
                    CheckboxList::make('dias')
                        ->hiddenLabel()
                        ->options(CalendarioService::DIAS_SEMANA)
                        ->columns(['default' => 2, 'md' => 4, 'xl' => 7])
                        ->required()
                        ->minItems(1),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['dias' => fn ($q) => $q->where('Activo', 1)->orderBy('Dia_semana')])
                ->withCount('secciones'))
            ->defaultSort('ID_jornada')
            ->columns([
                TextColumn::make('Nombre_jornada')->label('Jornada')->searchable(),
                TextColumn::make('Hora_inicio')->label('Inicio')->time('H:i'),
                TextColumn::make('Hora_fin')->label('Fin')->time('H:i'),
                TextColumn::make('Tolerancia_min')->label('Tolerancia')->suffix(' min'),
                TextColumn::make('Anticipacion_min')->label('Anticipación')->suffix(' min'),
                TextColumn::make('dias_habiles')
                    ->label('Días hábiles')
                    ->state(fn (Jornada $record) => $record->dias
                        ->map(fn (JornadaDia $dia) => mb_substr(CalendarioService::DIAS_SEMANA[$dia->Dia_semana] ?? '?', 0, 3))
                        ->all())
                    ->badge(),
                TextColumn::make('secciones_count')->label('Secciones'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    /** Días hábiles marcados (Activo = 1) para llenar el formulario. */
    public static function diasActivos(Jornada $jornada): array
    {
        return $jornada->dias()->where('Activo', 1)->orderBy('Dia_semana')->pluck('Dia_semana')->map(fn ($d) => (int) $d)->all();
    }

    /**
     * Guarda la jornada y sus días hábiles en una transacción (es catálogo,
     * no llama procedimientos). Un día desmarcado queda con Activo = 2 en
     * lugar de borrarse.
     *
     * @param  array<string, mixed>  $datos
     */
    public static function guardar(?Jornada $jornada, array $datos): Jornada
    {
        $dias = array_map('intval', $datos['dias'] ?? []);
        unset($datos['dias'], $datos['ventana']);

        return ErroresBd::capturar(fn () => DB::transaction(function () use ($jornada, $datos, $dias) {
            $jornada ??= new Jornada;
            $jornada->fill($datos)->save();

            foreach (array_keys(CalendarioService::DIAS_SEMANA) as $dia) {
                $marcado = in_array($dia, $dias, true);
                $fila = $jornada->dias()->where('Dia_semana', $dia)->first();

                if ($fila) {
                    $fila->update(['Activo' => $marcado ? 1 : 2]);
                } elseif ($marcado) {
                    $jornada->dias()->create(['Dia_semana' => $dia, 'Activo' => 1]);
                }
            }

            return $jornada->refresh();
        }));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListJornadas::route('/'),
            'create' => Pages\CreateJornada::route('/create'),
            'edit' => Pages\EditJornada::route('/{record}/edit'),
        ];
    }
}
