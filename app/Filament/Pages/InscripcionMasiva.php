<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Exceptions\ProcedimientoException;
use App\Models\Estudiante;
use App\Models\User;
use App\Services\MatriculaService;
use App\Services\ProcedimientosService;
use App\Services\SeccionesService;
use App\Support\Alcance;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Personas > Inscripción masiva. Primero el destino (jornada, sección y
 * fecha); hasta entonces todo lo demás está desactivado. Luego dos listas:
 *  - Estudiantes sin sección en el año: se marcan y se inscriben
 *    (sp_inscribir_estudiante). Se pueden filtrar por su sección anterior
 *    para pasar de grado a una clase completa.
 *  - Trasladar desde otra sección del mismo año: se elige la sección de
 *    origen, aparecen sus estudiantes y se trasladan los marcados
 *    (sp_trasladar_estudiante).
 * Cada estudiante es una llamada al procedimiento, así que un error no
 * detiene a los demás; los que fallan quedan marcados con el motivo en el
 * resultado.
 */
class InscripcionMasiva extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Personas';

    protected static ?string $navigationLabel = 'Inscripción masiva';

    protected static ?string $title = 'Inscripción masiva';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'inscripcion-masiva';

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** @var list<array{Codigo: string, Estudiante: string, Resultado: string, Detalle: ?string, Correcto: bool}> */
    public array $resultados = [];

    /** Consultas de la petición en curso: el formulario las pide varias veces al dibujarse. */
    private array $memoria = [];

    public static function canAccess(): bool
    {
        return Alcance::puede(User::actual(), Permiso::Matricula);
    }

    public function mount(): void
    {
        $this->form->fill(['fecha' => now()->toDateString(), 'sinSeccion' => [], 'trasladar' => []]);
    }

    public function form(Schema $schema): Schema
    {
        $sinDestino = fn (Get $get) => blank($get('seccion'));
        $aviso = fn () => Text::make('Elija primero la jornada y la sección destino.')
            ->color('gray')
            ->visible($sinDestino);

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Destino')
                    ->description('La sección a la que van los estudiantes. Las listas de abajo se activan al elegirla.')
                    ->columns(3)
                    ->components([
                        Select::make('jornada')
                            ->label('Jornada')
                            ->options(fn () => app(SeccionesService::class)->jornadasConSecciones())
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set) {
                                $set('seccion', null);
                                $this->limpiarListas($set);
                            }),
                        Select::make('seccion')
                            ->label('Sección destino')
                            ->options(fn (Get $get) => filled($get('jornada'))
                                ? app(SeccionesService::class)->opciones(jornada: (int) $get('jornada'))
                                : [])
                            ->placeholder(fn (Get $get) => filled($get('jornada')) ? 'Elija la sección' : 'Elija primero la jornada')
                            ->disabled(fn (Get $get) => blank($get('jornada')))
                            ->searchable()
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $this->limpiarListas($set)),
                        DatePicker::make('fecha')
                            ->label('Fecha de inicio')
                            ->helperText('Primer día en la sección destino, dentro de su año.')
                            ->required()
                            ->disabled($sinDestino),
                    ]),

                Section::make('Estudiantes sin sección')
                    ->description(fn (Get $get) => filled($get('seccion'))
                        ? 'Activos que no están inscritos en '.$this->anioDestino().'. Marque los que va a inscribir en la sección destino.'
                        : 'Activos que todavía no tienen sección en el año de la sección destino.')
                    ->components([
                        $aviso(),
                        Select::make('anterior')
                            ->label('Mostrar solo los de la sección')
                            ->helperText('Opcional. Su última sección; sirve para pasar de grado a una clase completa.')
                            ->placeholder('Todos')
                            ->options(fn () => $this->seccionesAnteriores())
                            ->searchable()
                            ->live()
                            ->disabled($sinDestino)
                            ->hidden($sinDestino),
                        CheckboxList::make('sinSeccion')
                            ->label(fn () => 'Estudiantes ('.count($this->opcionesSinSeccion()).')')
                            ->options(fn () => $this->opcionesSinSeccion())
                            ->descriptions(fn () => $this->descripcionesSinSeccion())
                            ->searchable()
                            ->searchPrompt('Buscar por código, nombre o apellido')
                            ->noSearchResultsMessage('Ningún estudiante coincide.')
                            ->bulkToggleable()
                            ->columns(3)
                            ->gridDirection('row')
                            ->live()
                            ->disabled($sinDestino)
                            ->hidden(fn (Get $get) => blank($get('seccion')) || $this->opcionesSinSeccion() === []),
                        Text::make('No hay estudiantes activos sin sección en ese año.')
                            ->color('gray')
                            ->visible(fn (Get $get) => filled($get('seccion')) && $this->opcionesSinSeccion() === []),
                        Actions::make([
                            Action::make('inscribir')
                                ->label(fn () => 'Inscribir '.self::cantidad(count($this->data['sinSeccion'] ?? []), 'seleccionado', 'seleccionados'))
                                ->icon('heroicon-o-user-plus')
                                ->disabled(fn () => blank($this->data['seccion'] ?? null) || ($this->data['sinSeccion'] ?? []) === [])
                                ->modalHeading('Inscribir estudiantes')
                                ->modalDescription(fn () => 'Se inscribirá a '.self::cantidad(count($this->data['sinSeccion'] ?? []), 'estudiante', 'estudiantes')
                                    .' en '.$this->textoDestino().' desde el '.$this->fechaTexto().'.')
                                ->modalWidth('lg')
                                ->schema([
                                    TextInput::make('observacion')
                                        ->label('Observación')
                                        ->helperText('Opcional. Se guarda igual para todos.')
                                        ->maxLength(255),
                                ])
                                ->modalSubmitActionLabel('Inscribir')
                                ->action(fn (array $data) => $this->inscribir($data['observacion'] ?? null)),
                        ])->key('accionesInscribir'),
                    ]),

                Section::make('Trasladar desde otra sección')
                    ->description('Mueve a la sección destino a estudiantes inscritos en otra sección del mismo año. Su inscripción actual termina el día anterior a la fecha de inicio.')
                    ->components([
                        $aviso(),
                        Select::make('origen')
                            ->label('Sección de origen')
                            ->options(fn () => $this->seccionesOrigen())
                            ->placeholder('Elija la sección')
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('trasladar', []))
                            ->disabled($sinDestino)
                            ->hidden($sinDestino),
                        CheckboxList::make('trasladar')
                            ->label(fn () => 'Estudiantes de la sección ('.count($this->opcionesOrigen()).')')
                            ->options(fn () => $this->opcionesOrigen())
                            ->searchable()
                            ->searchPrompt('Buscar por código, nombre o apellido')
                            ->noSearchResultsMessage('Ningún estudiante coincide.')
                            ->bulkToggleable()
                            ->columns(3)
                            ->gridDirection('row')
                            ->live()
                            ->disabled($sinDestino)
                            ->hidden(fn (Get $get) => blank($get('seccion')) || blank($get('origen'))),
                        Actions::make([
                            Action::make('trasladarSeleccionados')
                                ->label(fn () => 'Trasladar '.self::cantidad(count($this->data['trasladar'] ?? []), 'seleccionado', 'seleccionados'))
                                ->icon('heroicon-o-arrows-right-left')
                                ->color('info')
                                ->disabled(fn () => blank($this->data['seccion'] ?? null) || ($this->data['trasladar'] ?? []) === [])
                                ->modalHeading('Trasladar estudiantes')
                                ->modalDescription(fn () => 'Se trasladará a '.self::cantidad(count($this->data['trasladar'] ?? []), 'estudiante', 'estudiantes')
                                    .' a '.$this->textoDestino().' desde el '.$this->fechaTexto().'. Su inscripción actual termina el día anterior.')
                                ->modalWidth('lg')
                                ->schema([
                                    TextInput::make('motivo')
                                        ->label('Motivo del traslado')
                                        ->helperText('Se guarda igual para todos.')
                                        ->required()
                                        ->maxLength(255),
                                ])
                                ->modalSubmitActionLabel('Trasladar')
                                ->action(fn (array $data) => $this->trasladar($data['motivo'])),
                        ])->key('accionesTrasladar'),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
            Section::make('Resultado')
                ->visible(fn () => $this->resultados !== [])
                ->components([
                    RepeatableEntry::make('resultados')
                        ->hiddenLabel()
                        ->state(fn () => $this->resultados)
                        ->table([
                            TableColumn::make('Código'),
                            TableColumn::make('Estudiante'),
                            TableColumn::make('Resultado'),
                            TableColumn::make('Detalle'),
                        ])
                        ->schema([
                            TextEntry::make('Codigo'),
                            TextEntry::make('Estudiante'),
                            TextEntry::make('Resultado')
                                ->badge()
                                ->color(fn (string $state) => str_starts_with($state, 'No ') ? 'danger' : 'success'),
                            TextEntry::make('Detalle')->placeholder('—'),
                        ]),
                ]),
        ]);
    }

    protected function inscribir(?string $observacion): void
    {
        $destino = $this->destino();
        $observacion = trim((string) $observacion) ?: null;

        $pendientes = $this->procesar(
            $this->data['sinSeccion'] ?? [],
            fn (ProcedimientosService $sp, int $id) => $sp->inscribirEstudiante($id, $destino['seccion'], $destino['fecha'], $observacion),
            fn (array $fila) => ($fila['Tipo_ingreso'] ?? '') === 'REINGRESO' ? 'Reingreso' : 'Inscrito',
            'No inscrito',
        );

        $this->data['sinSeccion'] = $pendientes;
        $this->notificarResultado('inscritos', $pendientes);
    }

    protected function trasladar(string $motivo): void
    {
        $destino = $this->destino();
        $motivo = trim($motivo);

        $pendientes = $this->procesar(
            $this->data['trasladar'] ?? [],
            fn (ProcedimientosService $sp, int $id) => $sp->trasladarEstudiante($id, $destino['seccion'], $destino['fecha'], $motivo),
            fn () => 'Trasladado',
            'No trasladado',
        );

        $this->data['trasladar'] = $pendientes;
        $this->notificarResultado('trasladados', $pendientes);
    }

    /**
     * Llama al procedimiento con cada estudiante y arma el resultado.
     *
     * @param  list<int|string>  $ids
     * @param  Closure(ProcedimientosService, int): array  $llamar
     * @param  Closure(array): string  $exito
     * @return list<int> los que no se pudieron procesar
     */
    private function procesar(array $ids, Closure $llamar, Closure $exito, string $fallo): array
    {
        $sp = app(ProcedimientosService::class);
        $this->resultados = [];
        $pendientes = [];

        $estudiantes = Estudiante::query()
            ->whereIn('ID_estudiante', array_map('intval', $ids))
            ->orderBy('Apellido')
            ->orderBy('Nombre')
            ->get();

        foreach ($estudiantes as $estudiante) {
            $fila = ['Codigo' => $estudiante->Codigo_personal, 'Estudiante' => "{$estudiante->Apellido}, {$estudiante->Nombre}"];

            try {
                $resultado = $llamar($sp, $estudiante->ID_estudiante)[0] ?? [];
                $this->resultados[] = $fila + ['Resultado' => $exito($resultado), 'Detalle' => $resultado['Grado_seccion_texto'] ?? null, 'Correcto' => true];
            } catch (ProcedimientoException $e) {
                $pendientes[] = $estudiante->ID_estudiante;
                $this->resultados[] = $fila + ['Resultado' => $fallo, 'Detalle' => $e->getMessage(), 'Correcto' => false];
            }
        }

        $this->memoria = []; // las listas cambiaron

        return $pendientes;
    }

    /** @param  list<int>  $pendientes */
    private function notificarResultado(string $verbo, array $pendientes): void
    {
        $total = count($this->resultados);
        $correctos = $total - count($pendientes);

        Notification::make()
            ->title("{$correctos} de {$total} estudiantes {$verbo}")
            ->body($pendientes === [] ? null : 'Los que no se pudieron siguen marcados; el motivo de cada uno está en el resultado.')
            ->status($pendientes === [] ? 'success' : 'warning')
            ->send();
    }

    /** @return array{seccion: int, fecha: string} */
    private function destino(): array
    {
        $errores = array_filter([
            'data.seccion' => blank($this->data['seccion'] ?? null) ? 'Elija la sección destino.' : null,
            'data.fecha' => blank($this->data['fecha'] ?? null) ? 'Indique la fecha de inicio.' : null,
        ]);

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }

        return ['seccion' => (int) $this->data['seccion'], 'fecha' => (string) $this->data['fecha']];
    }

    private function limpiarListas(Set $set): void
    {
        $set('anterior', null);
        $set('sinSeccion', []);
        $set('origen', null);
        $set('trasladar', []);
    }

    private function anioDestino(): ?int
    {
        $seccion = $this->data['seccion'] ?? null;

        if (blank($seccion)) {
            return null;
        }

        return $this->memoria["anio.{$seccion}"] ??= ((int) DB::table('Grado_seccion')->where('ID_gradoseccion', $seccion)->value('Anio') ?: null);
    }

    private function textoDestino(): string
    {
        $seccion = (int) ($this->data['seccion'] ?? 0);

        return app(SeccionesService::class)->opciones(jornada: (int) ($this->data['jornada'] ?? 0) ?: null)[$seccion] ?? 'la sección destino';
    }

    private function fechaTexto(): string
    {
        return filled($this->data['fecha'] ?? null) ? date('d/m/Y', strtotime((string) $this->data['fecha'])) : '—';
    }

    /**
     * Los sin sección del año del destino; con $filtrar, solo los de la
     * sección anterior elegida.
     *
     * @return Collection<int, object>
     */
    private function sinSeccion(bool $filtrar = true): Collection
    {
        $anio = $this->anioDestino();

        if ($anio === null) {
            return collect();
        }

        $todos = $this->memoria["sinSeccion.{$anio}"] ??= app(MatriculaService::class)->sinSeccion($anio);
        $anterior = $this->data['anterior'] ?? null;

        return $filtrar && filled($anterior) ? $todos->where('Ultima_seccion', (int) $anterior)->values() : $todos;
    }

    /** @return array<int, string> */
    private function opcionesSinSeccion(): array
    {
        return $this->sinSeccion()->mapWithKeys(fn ($e) => [$e->ID_estudiante => self::etiqueta($e)])->all();
    }

    /** @return array<int, string> */
    private function descripcionesSinSeccion(): array
    {
        return $this->sinSeccion()
            ->mapWithKeys(fn ($e) => [$e->ID_estudiante => $e->Ultima_texto ? "Antes: {$e->Ultima_texto}" : 'Sin inscripciones anteriores'])
            ->all();
    }

    /** Últimas secciones de los estudiantes sin sección, para filtrar la lista. @return array<int, string> */
    private function seccionesAnteriores(): array
    {
        return $this->sinSeccion(filtrar: false)
            ->filter(fn ($e) => $e->Ultima_seccion !== null)
            ->groupBy('Ultima_seccion')
            ->map(fn ($grupo) => "{$grupo->first()->Ultima_texto} · {$grupo->first()->Ultima_jornada} (".$grupo->count().')')
            ->sort()
            ->all();
    }

    /** Secciones del año del destino con estudiantes inscritos, sin el destino. @return array<int, string> */
    private function seccionesOrigen(): array
    {
        $anio = $this->anioDestino();

        if ($anio === null) {
            return [];
        }

        $conteo = app(MatriculaService::class)->inscritosPorSeccion($anio);
        $opciones = app(SeccionesService::class)->opciones($anio, (int) $this->data['seccion']);

        return collect($opciones)
            ->filter(fn ($texto, $id) => isset($conteo[$id]))
            ->map(fn ($texto, $id) => "{$texto} ({$conteo[$id]})")
            ->all();
    }

    /** @return array<int, string> */
    private function opcionesOrigen(): array
    {
        $origen = $this->data['origen'] ?? null;

        if (blank($origen) || blank($this->data['seccion'] ?? null)) {
            return [];
        }

        return app(MatriculaService::class)->inscritosEn((int) $origen)
            ->mapWithKeys(fn ($e) => [$e->ID_estudiante => self::etiqueta($e)])
            ->all();
    }

    private static function etiqueta(object $e): string
    {
        return "{$e->Codigo_personal} · {$e->Apellido}, {$e->Nombre}";
    }

    private static function cantidad(int $n, string $singular, string $plural): string
    {
        return $n.' '.($n === 1 ? $singular : $plural);
    }
}
