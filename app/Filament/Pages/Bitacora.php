<?php

namespace App\Filament\Pages;

use App\Enums\ApartadoBitacora;
use App\Enums\Permiso;
use App\Enums\TipoBitacora;
use App\Models\MovimientoBitacora;
use App\Models\User;
use App\Support\Alcance;
use App\Support\Bitacora as Anotador;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

/**
 * Administración > Bitácora: los movimientos del sistema en orden
 * cronológico, en tres apartados (administración y docentes, estudiantes y
 * sistema), con filtros por fechas, tipo de registro y usuario. Solo la ven
 * Superadmin y Administrador. Las filas las escribe App\Support\Bitacora.
 */
class Bitacora extends Page implements HasTable
{
    use HasTabs {
        updatedActiveTab as protected reiniciarAlCambiarApartado;
    }
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Administración';

    protected static ?string $navigationLabel = 'Bitácora';

    protected static ?string $title = 'Bitácora';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'bitacora';

    #[Url(as: 'apartado')]
    public ?string $activeTab = null;

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Bitacora);
    }

    public function mount(): void
    {
        // Lo que se anotó mientras MySQL no respondía.
        Anotador::recuperarPendientes();

        if (! ApartadoBitacora::tryFrom((string) $this->activeTab)) {
            $this->activeTab = null;
        }

        $this->loadDefaultActiveTab();
    }

    public function getSubheading(): ?string
    {
        return 'Lo más reciente primero. Abra un movimiento para ver todos sus datos.';
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $tabs = [];
        foreach (ApartadoBitacora::cases() as $apartado) {
            $tabs[$apartado->value] = Tab::make($apartado->etiqueta())
                ->icon($apartado->icono())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('apartado', $apartado->value));
        }

        // Errores de las últimas 24 horas, para que se vean sin abrir el apartado.
        $tabs[ApartadoBitacora::Sistema->value]
            ->badge(fn () => MovimientoBitacora::query()
                ->where('apartado', ApartadoBitacora::Sistema->value)
                ->where('fecha', '>=', now()->subDay())
                ->where('nivel', 'error')
                ->count() ?: null)
            ->badgeColor('danger')
            ->badgeTooltip('Errores en las últimas 24 horas');

        return $tabs;
    }

    public function updatedActiveTab(): void
    {
        $this->reiniciarAlCambiarApartado();

        // Cada apartado tiene sus propios tipos (Gravedad solo existe en Sistema).
        foreach (['tipo', 'nivel'] as $filtro) {
            if ($this->getTable()->getFilter($filtro)) {
                $this->removeTableFilter($filtro);
            }
        }
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getTabsContentComponent(),
            EmbeddedTable::make(),
        ]);
    }

    protected function apartado(): ApartadoBitacora
    {
        return ApartadoBitacora::tryFrom((string) $this->activeTab) ?? ApartadoBitacora::Administracion;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->modifyQueryWithActiveTab(MovimientoBitacora::query()))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('fecha')->orderByDesc('id'))
            ->deferLoading()
            ->poll('30s')
            ->columns([
                TextColumn::make('fecha')
                    ->label('Fecha y hora')
                    ->dateTime('d/m/Y H:i:s')
                    ->description(fn (MovimientoBitacora $record) => $record->fecha->diffForHumans())
                    ->sortable(),
                TextColumn::make('tipo')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => TipoBitacora::tryFrom($state)?->etiqueta() ?? $state)
                    ->color(fn (MovimientoBitacora $record) => self::color($record)),
                TextColumn::make('descripcion')
                    ->label('Movimiento')
                    ->description(fn (MovimientoBitacora $record) => $record->comentario
                        ? Str::limit(preg_replace('/\s*\R\s*/', ' · ', $record->comentario), 140)
                        : null)
                    ->wrap()
                    ->searchable(['descripcion', 'comentario']),
                TextColumn::make('usuario')
                    ->label('Usuario')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('ip')
                    ->label('IP')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('fechas')
                    ->schema([
                        DatePicker::make('desde')->label('Desde'),
                        DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->where('fecha', '>=', Carbon::parse($d)->startOfDay()))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->where('fecha', '<=', Carbon::parse($d)->endOfDay())))
                    ->indicateUsing(fn (array $data) => array_filter([
                        filled($data['desde'] ?? null) ? 'Desde '.Carbon::parse($data['desde'])->format('d/m/Y') : null,
                        filled($data['hasta'] ?? null) ? 'Hasta '.Carbon::parse($data['hasta'])->format('d/m/Y') : null,
                    ]))
                    ->columnSpan(2),
                SelectFilter::make('tipo')
                    ->label('Tipo de registro')
                    ->multiple()
                    ->options(fn () => TipoBitacora::opciones($this->apartado())),
                SelectFilter::make('usuario')
                    ->label('Usuario')
                    ->searchable()
                    ->options(fn () => MovimientoBitacora::query()
                        ->where('apartado', $this->apartado()->value)
                        ->whereNotNull('usuario')
                        ->distinct()
                        ->orderBy('usuario')
                        ->limit(500)
                        ->pluck('usuario', 'usuario')
                        ->all()),
                SelectFilter::make('nivel')
                    ->label('Gravedad')
                    ->options(['error' => 'Error', 'aviso' => 'Aviso', 'info' => 'Informativo'])
                    ->visible(fn () => $this->apartado() === ApartadoBitacora::Sistema),
            ])
            ->filtersFormColumns(2)
            ->recordAction('ver')
            ->recordActions([
                Action::make('ver')
                    ->label('Ver')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (MovimientoBitacora $record) => $record->tipoBitacora()?->etiqueta() ?? 'Movimiento')
                    ->modalDescription(fn (MovimientoBitacora $record) => $record->fecha->translatedFormat('l j \d\e F \d\e Y, H:i:s'))
                    ->modalContent(fn (MovimientoBitacora $record) => view('filament.bitacora.detalle', ['registro' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalWidth('2xl'),
            ])
            ->emptyStateHeading('Sin movimientos')
            ->emptyStateDescription('Aquí aparece lo que se registre en este apartado. Revise los filtros si esperaba ver algo.')
            ->emptyStateIcon('heroicon-o-clipboard-document-list')
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    public static function color(MovimientoBitacora $registro): string
    {
        return match ($registro->nivel) {
            'error' => 'danger',
            'aviso' => 'warning',
            default => $registro->tipoBitacora()?->color() ?? 'gray',
        };
    }
}
