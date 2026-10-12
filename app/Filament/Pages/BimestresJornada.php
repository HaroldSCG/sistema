<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcedimientoException;
use App\Models\CicloEscolar;
use App\Models\Jornada;
use App\Models\User;
use App\Policies\ConfiguracionPolicy;
use App\Services\CalendarioService;
use App\Services\ProcedimientosService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * Calendario académico > Bimestres por jornada: matriz jornada × B1–B4 del
 * año elegido. Las 8 fechas de una jornada se guardan juntas con
 * sp_configurar_bimestres_jornada; el inicio de cada bimestre se propone
 * como el día siguiente al fin del anterior, que es lo que exige la base.
 */
class BimestresJornada extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Calendario académico';

    protected static ?string $navigationLabel = 'Bimestres por jornada';

    protected static ?string $title = 'Bimestres por jornada';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'bimestres-por-jornada';

    #[Url]
    public ?int $anio = null;

    /** @var array<int, array<int, array<int, array{0: ?string, 1: ?string}>>> */
    protected array $fechasPorAnio = [];

    public static function canAccess(): bool
    {
        return ConfiguracionPolicy::permitido(User::actual());
    }

    public function mount(): void
    {
        $anios = CicloEscolar::query()->pluck('Anio')->map(fn ($a) => (int) $a);

        if (! $anios->contains($this->anio)) {
            $this->anio = $anios->contains((int) now()->year) ? (int) now()->year : $anios->max();
        }
    }

    public function filtros(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('anio')
                ->label('Año')
                ->options(fn () => CicloEscolar::query()->orderByDesc('Anio')->pluck('Anio', 'Anio')->all())
                ->placeholder('Primero cree un año académico')
                ->selectablePlaceholder(false)
                ->live(),
        ])->columns(4);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('filtros'),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        $columnas = [
            TextColumn::make('Nombre_jornada')->label('Jornada'),
        ];

        foreach ([1, 2, 3, 4] as $unidad) {
            $columnas[] = TextColumn::make("b{$unidad}")
                ->label("Bimestre {$unidad}")
                ->state(fn (Jornada $record) => $this->rango($record->ID_jornada, $unidad))
                ->placeholder('Sin fechas');
        }

        return $table
            ->query(Jornada::query()->orderBy('ID_jornada'))
            ->columns($columnas)
            ->paginated(false)
            ->emptyStateHeading('No hay jornadas')
            ->recordActions([
                Action::make('configurar')
                    ->label('Fechas')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn () => filled($this->anio))
                    ->modalHeading(fn (Jornada $record) => "Bimestres {$this->anio} · {$record->Nombre_jornada}")
                    ->modalDescription('Cada bimestre empieza el día siguiente al fin del anterior. Las fechas deben quedar dentro del año.')
                    ->fillForm(fn (Jornada $record) => $this->formulario($record->ID_jornada))
                    ->schema(fn () => $this->camposFechas())
                    ->action(function (array $data, Jornada $record, Action $action) {
                        $bimestres = [];
                        foreach ([1, 2, 3, 4] as $unidad) {
                            $bimestres[$unidad] = [$data["b{$unidad}_inicio"], $data["b{$unidad}_fin"]];
                        }

                        try {
                            app(ProcedimientosService::class)->configurarBimestresJornada((int) $this->anio, $record->ID_jornada, $bimestres);
                        } catch (ProcedimientoException $e) {
                            $e->notificar();
                            $action->halt();
                        }

                        unset($this->fechasPorAnio[$this->anio]);

                        Notification::make()
                            ->title("Bimestres de {$record->Nombre_jornada} guardados")
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /** @return array<Component> */
    protected function camposFechas(): array
    {
        $campos = [];

        foreach ([1, 2, 3, 4] as $unidad) {
            $campos[] = Fieldset::make("Bimestre {$unidad}")
                ->columns(2)
                ->schema([
                    DatePicker::make("b{$unidad}_inicio")
                        ->label('Inicio')
                        ->required()
                        ->minDate(fn () => "{$this->anio}-01-01")
                        ->maxDate(fn () => "{$this->anio}-12-31"),
                    DatePicker::make("b{$unidad}_fin")
                        ->label('Fin')
                        ->required()
                        ->afterOrEqual("b{$unidad}_inicio")
                        ->minDate(fn () => "{$this->anio}-01-01")
                        ->maxDate(fn () => "{$this->anio}-12-31")
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (?string $state, Set $set) use ($unidad) {
                            if ($unidad < 4 && filled($state)) {
                                $set('b'.($unidad + 1).'_inicio', Carbon::parse($state)->addDay()->toDateString());
                            }
                        }),
                ]);
        }

        return $campos;
    }

    /** @return array<string, ?string> */
    protected function formulario(int $idJornada): array
    {
        $datos = [];
        foreach ([1, 2, 3, 4] as $unidad) {
            [$inicio, $fin] = $this->fechas()[$idJornada][$unidad] ?? [null, null];
            $datos["b{$unidad}_inicio"] = $inicio;
            $datos["b{$unidad}_fin"] = $fin;
        }

        return $datos;
    }

    protected function rango(int $idJornada, int $unidad): ?string
    {
        [$inicio, $fin] = $this->fechas()[$idJornada][$unidad] ?? [null, null];

        if (blank($inicio) || blank($fin)) {
            return null;
        }

        return Carbon::parse($inicio)->format('d/m').' – '.Carbon::parse($fin)->format('d/m');
    }

    /** @return array<int, array<int, array{0: ?string, 1: ?string}>> */
    protected function fechas(): array
    {
        if (blank($this->anio)) {
            return [];
        }

        return $this->fechasPorAnio[$this->anio] ??= app(CalendarioService::class)->fechasBimestres((int) $this->anio);
    }
}
