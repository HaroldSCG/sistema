<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Models\CierreAsistencia;
use App\Models\Jornada;
use App\Models\User;
use App\Services\AsistenciaService;
use App\Services\MantenimientoService;
use App\Services\ProcedimientosService;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/**
 * Asistencia > Cierres: días cerrados por jornada y los días lectivos
 * pasados que quedaron sin cierre. Cerrar día → sp_cerrar_asistencia_dia;
 * Ejecutar cierre pendiente → sp_cerrar_asistencia_pendiente, lo mismo que
 * hace el evento ev_cerrar_asistencia cada minuto.
 */
class CierresAsistencia extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';

    protected static ?string $navigationLabel = 'Cierres';

    protected static ?string $title = 'Cierres de asistencia';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-lock-closed';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'cierres';

    /** @var list<array{ID_jornada: int, Nombre_jornada: string, Fecha: string}>|null */
    protected ?array $pendientes = null;

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Cierre);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cerrar')
                ->label('Cerrar día')
                ->icon('heroicon-o-lock-closed')
                ->modalDescription('Genera Ausente para los inscritos sin registro y registra el cierre. Se puede repetir: no duplica nada.')
                ->modalSubmitActionLabel('Cerrar día')
                ->fillForm(fn () => $this->pendientes() === [] ? [] : [
                    'pendiente' => $this->clave($this->pendientes()[0]),
                    'jornada' => $this->pendientes()[0]['ID_jornada'],
                    'fecha' => $this->pendientes()[0]['Fecha'],
                ])
                ->schema([
                    Select::make('pendiente')
                        ->label('Día sin cierre')
                        ->options(fn () => collect($this->pendientes())->mapWithKeys(fn (array $d) => [
                            $this->clave($d) => "{$d['Nombre_jornada']} · ".Carbon::parse($d['Fecha'])->translatedFormat('D d/m/Y'),
                        ])->all())
                        ->placeholder('Ninguno')
                        ->live()
                        ->dehydrated(false)
                        ->afterStateUpdated(function (?string $state, Set $set) {
                            if (filled($state)) {
                                [$jornada, $fecha] = explode('|', $state);
                                $set('jornada', (int) $jornada);
                                $set('fecha', $fecha);
                            }
                        }),
                    Select::make('jornada')
                        ->label('Jornada')
                        ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all())
                        ->required(),
                    DatePicker::make('fecha')
                        ->label('Fecha')
                        ->maxDate(now()->toDateString())
                        ->required(),
                ])
                ->action(function (array $data, Action $action) {
                    try {
                        $fila = app(ProcedimientosService::class)->cerrarAsistenciaDia((int) $data['jornada'], $data['fecha'])[0] ?? [];
                    } catch (ProcedimientoException $e) {
                        $e->notificar();
                        $action->halt();
                    }

                    $this->pendientes = null;

                    Notification::make()
                        ->title('Día cerrado')
                        ->body(($fila['Ausencias_generadas'] ?? 0).' ausencias generadas.')
                        ->success()
                        ->send();
                }),
            Action::make('pendiente')
                ->label('Ejecutar cierre pendiente')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Cierra, en cada jornada, los días lectivos ya terminados posteriores a su último cierre. Es lo que hace el cierre automático cada minuto.')
                ->action(function () {
                    $antes = CierreAsistencia::query()->count();

                    try {
                        app(ProcedimientosService::class)->cerrarAsistenciaPendiente();
                    } catch (ProcedimientoException $e) {
                        $e->notificar();

                        return;
                    }

                    $this->pendientes = null;

                    Notification::make()
                        ->title((CierreAsistencia::query()->count() - $antes).' días cerrados')
                        ->success()
                        ->send();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make('El cierre automático está apagado en el servidor')
                ->description('El evento ev_cerrar_asistencia no corre mientras event_scheduler esté en OFF. Actívelo en MySQL (SET GLOBAL event_scheduler = ON y en la configuración del servidor).')
                ->danger()
                ->visible(fn () => ! app(MantenimientoService::class)->programadorEncendido()),
            Callout::make('Todos los días lectivos ya terminados tienen cierre')
                ->success()
                ->visible(fn () => $this->pendientes() === []),
            Section::make(fn () => count($this->pendientes()).' días sin cierre')
                ->description('Días lectivos de este año que ya terminaron y no tienen cierre. Los anteriores al último cierre de su jornada no los revisa el cierre automático: ciérrelos con Cerrar día.')
                ->visible(fn () => $this->pendientes() !== [])
                ->components([
                    RepeatableEntry::make('pendientes')
                        ->hiddenLabel()
                        ->state(fn () => $this->resumenPendientes())
                        ->table([
                            TableColumn::make('Jornada'),
                            TableColumn::make('Días'),
                            TableColumn::make('Primero'),
                            TableColumn::make('Último'),
                        ])
                        ->schema([
                            TextEntry::make('Nombre_jornada'),
                            TextEntry::make('Dias'),
                            TextEntry::make('Primero')->date('D d/m/Y'),
                            TextEntry::make('Ultimo')->date('D d/m/Y'),
                        ]),
                ]),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(CierreAsistencia::query()->with('jornada'))
            ->defaultSort('Fecha', 'desc')
            ->heading('Días cerrados')
            ->columns([
                TextColumn::make('Fecha')->date('D d/m/Y')->sortable(),
                TextColumn::make('jornada.Nombre_jornada')->label('Jornada'),
                TextColumn::make('Ausencias_generadas')->label('Ausencias generadas')->numeric(),
                TextColumn::make('Usuario_cierre')->label('Cerró'),
                TextColumn::make('Fecha_cierre')->label('Cuándo')->dateTime('d/m/Y H:i'),
            ])
            ->filters([
                SelectFilter::make('ID_jornada')
                    ->label('Jornada')
                    ->options(fn () => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada')->all()),
            ]);
    }

    /** @return list<array{ID_jornada: int, Nombre_jornada: string, Fecha: string}> */
    protected function pendientes(): array
    {
        return $this->pendientes ??= app(AsistenciaService::class)->diasSinCierre();
    }

    /**
     * Un renglón por jornada: cuántos días y el primero y el último.
     *
     * @return list<array{Nombre_jornada: string, Dias: int, Primero: string, Ultimo: string}>
     */
    protected function resumenPendientes(): array
    {
        return collect($this->pendientes())
            ->groupBy('ID_jornada')
            ->map(fn ($dias) => [
                'Nombre_jornada' => $dias->first()['Nombre_jornada'],
                'Dias' => $dias->count(),
                'Primero' => $dias->min('Fecha'),
                'Ultimo' => $dias->max('Fecha'),
            ])
            ->values()
            ->all();
    }

    /** @param  array{ID_jornada: int, Fecha: string}  $dia */
    protected function clave(array $dia): string
    {
        return "{$dia['ID_jornada']}|{$dia['Fecha']}";
    }
}
