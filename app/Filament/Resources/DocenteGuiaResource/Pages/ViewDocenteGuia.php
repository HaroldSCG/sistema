<?php

namespace App\Filament\Resources\DocenteGuiaResource\Pages;

use App\Filament\Concerns\ConsultaFilas;
use App\Filament\Resources\DocenteGuiaResource;
use App\Filament\Resources\UserResource;
use App\Models\DocenteGuia;
use App\Services\AsignacionesService;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/** Ficha del docente: datos y su historial de asignaciones. */
class ViewDocenteGuia extends ViewRecord
{
    use ConsultaFilas;

    protected static string $resource = DocenteGuiaResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var DocenteGuia $docente */
        $docente = $this->getRecord();

        return "{$docente->Nombre} {$docente->Apellido}";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('usuario')
                ->label('Editar en Usuarios')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->url(fn (DocenteGuia $record) => UserResource::getUrl('edit', ['record' => $record->ID_usuario]))
                ->visible(fn (DocenteGuia $record) => filled($record->ID_usuario) && $record->usuario && UserResource::canEdit($record->usuario)),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make()
                    ->columns(['default' => 2, 'lg' => 4])
                    ->components([
                        TextEntry::make('Codigo_docente')->label('Código'),
                        TextEntry::make('Estado')
                            ->badge()
                            ->formatStateUsing(fn (int $state) => $state === 1 ? 'Activo' : 'Inactivo')
                            ->color(fn (int $state) => $state === 1 ? 'success' : 'gray'),
                        TextEntry::make('Correo')->placeholder('—'),
                        TextEntry::make('Telefono')->label('Teléfono')->placeholder('—'),
                        TextEntry::make('Fecha_ingreso')->label('Fecha de ingreso')->date('d/m/Y')->placeholder('—'),
                        TextEntry::make('usuario.email')->label('Usuario')->placeholder('Sin acceso al sistema'),
                        TextEntry::make('usuario.roles.name')->label('Roles')->badge()->placeholder('Ninguno'),
                    ]),
                Section::make('Historial de asignaciones')
                    ->components([
                        RepeatableEntry::make('asignaciones')
                            ->hiddenLabel()
                            ->state(fn (DocenteGuia $record) => $this->filas(
                                'SELECT Anio, Seccion, Nombre_jornada, Fecha_inicio, Fecha_fin_efectiva, Estado_actual, Motivo_cambio
                                   FROM v_asignacion_docente WHERE ID_docente = ?
                                  ORDER BY Fecha_inicio DESC, ID_asignacion DESC',
                                [$record->getKey()],
                            ))
                            ->placeholder('Nunca ha tenido una sección asignada.')
                            ->table([
                                TableColumn::make('Año'),
                                TableColumn::make('Sección'),
                                TableColumn::make('Jornada'),
                                TableColumn::make('Desde'),
                                TableColumn::make('Hasta'),
                                TableColumn::make('Estado'),
                                TableColumn::make('Motivo'),
                            ])
                            ->schema([
                                TextEntry::make('Anio'),
                                TextEntry::make('Seccion'),
                                TextEntry::make('Nombre_jornada'),
                                TextEntry::make('Fecha_inicio')->date('d/m/Y'),
                                TextEntry::make('Fecha_fin_efectiva')->date('d/m/Y'),
                                TextEntry::make('Estado_actual')->badge()->color(fn (string $state) => AsignacionesService::color($state)),
                                TextEntry::make('Motivo_cambio')->placeholder('—'),
                            ]),
                    ]),
            ]);
    }
}
