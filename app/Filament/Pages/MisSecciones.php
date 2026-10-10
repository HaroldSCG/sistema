<?php

namespace App\Filament\Pages;

use App\Filament\Resources\EstudianteResource;
use App\Models\AsignacionDocente;
use App\Models\User;
use App\Services\AsignacionesService;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Mis secciones: las asignaciones activas y programadas del docente guía
 * que entra. Solo aparece para usuarios con Docente_guia en estado 1, con
 * o sin otros roles.
 */
class MisSecciones extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationLabel = 'Mis secciones';

    protected static ?string $title = 'Mis secciones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = -1;

    protected static ?string $slug = 'mis-secciones';

    public static function canAccess(): bool
    {
        return (bool) User::actual()?->esDocenteActivo();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => AsignacionDocente::query()
                ->join('v_asignacion_docente as va', 'va.ID_asignacion', '=', 'Asignacion_docente.ID_asignacion')
                ->where('va.ID_usuario', Auth::id())
                ->whereIn('va.ID_estado_actual', [1, 3])
                ->select('Asignacion_docente.*', 'va.Seccion', 'va.Nombre_jornada', 'va.Fecha_fin_efectiva', 'va.Estado_actual')
                ->selectSub(
                    DB::table('v_historial_estudiante as vh')
                        ->selectRaw('COUNT(*)')
                        ->whereColumn('vh.ID_gradoseccion', 'Asignacion_docente.ID_gradoseccion')
                        ->where('vh.Vigente', 1),
                    'Inscritos_vigentes',
                )
                ->orderBy('va.Fecha_inicio'))
            ->paginated(false)
            ->emptyStateHeading('No tiene secciones asignadas hoy')
            ->emptyStateDescription('Cuando un administrador le asigne una sección, aparecerá aquí.')
            ->columns([
                TextColumn::make('Seccion')->label('Sección')->wrap(),
                TextColumn::make('Nombre_jornada')->label('Jornada'),
                TextColumn::make('Fecha_inicio')->label('Desde')->date('d/m/Y'),
                TextColumn::make('Fecha_fin_efectiva')->label('Hasta')->date('d/m/Y'),
                TextColumn::make('Estado_actual')->label('Estado')->badge()->color(fn (string $state) => AsignacionesService::color($state)),
                TextColumn::make('Inscritos_vigentes')->label('Inscritos'),
            ])
            ->recordActions([
                Action::make('estudiantes')
                    ->label('Estudiantes')
                    ->icon('heroicon-o-user-group')
                    ->visible(fn (AsignacionDocente $record) => $record->Estado_actual === 'Activa')
                    ->url(fn (AsignacionDocente $record) => EstudianteResource::getUrl('index', [
                        'filters' => ['seccion' => ['value' => $record->ID_gradoseccion]],
                    ])),
                Action::make('codigosQr')
                    ->label('Códigos QR')
                    ->icon('heroicon-o-qr-code')
                    ->visible(fn (AsignacionDocente $record) => $record->Estado_actual === 'Activa')
                    ->url(fn (AsignacionDocente $record) => route('filament.admin.qr.seccion', $record->ID_gradoseccion), shouldOpenInNewTab: true),
            ]);
    }
}
