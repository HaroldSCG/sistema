<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\DocenteGuiaResource\Pages;
use App\Models\DocenteGuia;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Docentes guía: listado y ficha de solo lectura. Un docente nace al marcar
 * "Es docente guía" en Usuarios y se desactiva al desmarcarla; nada más
 * escribe en Docente_guia.
 */
class DocenteGuiaResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = DocenteGuia::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Personas';

    protected static ?string $navigationLabel = 'Docentes guía';

    protected static ?string $modelLabel = 'docente guía';

    protected static ?string $pluralModelLabel = 'docentes guía';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'docentes';

    /** Secciones con asignación activa hoy, separadas por punto y coma. */
    public static function conSecciones(Builder $query): Builder
    {
        return $query
            ->select('Docente_guia.*')
            ->selectSub(
                DB::table('v_asignacion_docente as va')
                    ->selectRaw("GROUP_CONCAT(va.Seccion ORDER BY va.Seccion SEPARATOR '; ')")
                    ->whereColumn('va.ID_docente', 'Docente_guia.ID_docente')
                    ->where('va.ID_estado_actual', 1),
                'Secciones_vigentes',
            );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => static::conSecciones($query)->with('usuario.roles'))
            ->defaultSort(fn (Builder $query) => $query->orderBy('Docente_guia.Apellido')->orderBy('Docente_guia.Nombre'))
            ->columns([
                TextColumn::make('Codigo_docente')->label('Código')->searchable()->sortable(),
                TextColumn::make('Apellido')
                    ->label('Docente')
                    ->formatStateUsing(fn (DocenteGuia $record) => "{$record->Apellido}, {$record->Nombre}")
                    ->searchable(['Apellido', 'Nombre'])
                    ->sortable(['Apellido', 'Nombre']),
                TextColumn::make('Correo')->label('Correo')->placeholder('—')->searchable(),
                TextColumn::make('Estado')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => $state === 1 ? 'Activo' : 'Inactivo')
                    ->color(fn (int $state) => $state === 1 ? 'success' : 'gray'),
                TextColumn::make('Secciones_vigentes')->label('Secciones vigentes')->placeholder('Ninguna')->wrap(),
                TextColumn::make('usuario.email')->label('Usuario')->placeholder('Sin acceso')->toggleable(),
                TextColumn::make('usuario.roles.name')->label('Roles')->badge()->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('Estado')->options([1 => 'Activo', 2 => 'Inactivo'])->default(1),
                TernaryFilter::make('con_seccion')
                    ->label('Sección vigente')
                    ->trueLabel('Con sección')
                    ->falseLabel('Sin sección')
                    ->queries(
                        true: fn (Builder $q) => $q->whereIn('Docente_guia.ID_docente', DB::table('v_asignacion_docente')->select('ID_docente')->where('ID_estado_actual', 1)),
                        false: fn (Builder $q) => $q->whereNotIn('Docente_guia.ID_docente', DB::table('v_asignacion_docente')->select('ID_docente')->where('ID_estado_actual', 1)),
                    ),
            ])
            ->recordActions([
                ViewAction::make()->label('Ficha'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDocentesGuia::route('/'),
            'view' => Pages\ViewDocenteGuia::route('/{record}'),
        ];
    }
}
