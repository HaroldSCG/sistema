<?php

namespace App\Filament\Resources\GradoSeccionResource\Pages;

use App\Filament\Concerns\ConsultaFilas;
use App\Filament\Resources\GradoSeccionResource;
use App\Models\GradoSeccion;
use App\Services\AsignacionesService;
use App\Services\SeccionesService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * Detalle de sección: datos y pestañas Estudiantes, Docentes, Asistencia
 * (v_metricas_asistencia_seccion) y Actitudinal (v_resumen_actitudinal).
 * Las pestañas se llenan a medida que las metas de matrícula, asistencia y
 * control actitudinal registran datos.
 */
class ViewGradoSeccion extends ViewRecord
{
    use ConsultaFilas;

    protected static string $resource = GradoSeccionResource::class;

    public function getTitle(): string|Htmlable
    {
        return DB::selectOne('SELECT fn_texto_grado_seccion(?) AS t', [$this->getRecord()->getKey()])->t ?? 'Sección';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('codigosQr')
                ->label('Imprimir códigos QR')
                ->icon('heroicon-o-qr-code')
                ->color('gray')
                ->url(fn (GradoSeccion $record) => route('filament.admin.qr.seccion', $record), shouldOpenInNewTab: true),
            Action::make('descargarQr')
                ->label('Descargar QR en PNG')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('Un .zip con un PNG por estudiante inscrito hoy, con su nombre completo.')
                ->url(fn (GradoSeccion $record) => route('filament.admin.qr.seccion.descargar', $record))
                ->extraAttributes(['download' => true]),
            EditAction::make(),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Callout::make('La estructura de esta sección ya no se puede cambiar')
                    ->info()
                    ->description('Tiene estudiantes o docentes. Cambiar su año, nivel, grado, sección, jornada o carrera falsearía el historial y la asistencia.')
                    ->visible(fn (GradoSeccion $record) => SeccionesService::tieneDependientes($record)),
                Section::make()
                    ->columns(4)
                    ->components([
                        TextEntry::make('Anio')->label('Año'),
                        TextEntry::make('nivel.Nombre_nivel')->label('Nivel'),
                        TextEntry::make('jornada.Nombre_jornada')->label('Jornada'),
                        TextEntry::make('carrera.Nombre_carrera')->label('Carrera')->placeholder('—'),
                    ]),
                Tabs::make()->tabs([
                    Tab::make('Estudiantes')->schema([
                        RepeatableEntry::make('estudiantes')
                            ->hiddenLabel()
                            ->state(fn (GradoSeccion $record) => $this->filas(
                                'SELECT Codigo_personal, Nombre_completo, Fecha_inicio, Fecha_fin_efectiva, Tipo_ingreso, Tipo_salida, Vigente
                                   FROM v_historial_estudiante WHERE ID_gradoseccion = ?
                                  ORDER BY Vigente DESC, Nombre_completo',
                                [$record->getKey()],
                            ))
                            ->placeholder('Sin estudiantes inscritos.')
                            ->table([
                                TableColumn::make('Código'),
                                TableColumn::make('Nombre'),
                                TableColumn::make('Desde'),
                                TableColumn::make('Hasta'),
                                TableColumn::make('Ingreso'),
                                TableColumn::make('Salida'),
                                TableColumn::make('Vigente'),
                            ])
                            ->schema([
                                TextEntry::make('Codigo_personal'),
                                TextEntry::make('Nombre_completo'),
                                TextEntry::make('Fecha_inicio')->date('d/m/Y'),
                                TextEntry::make('Fecha_fin_efectiva')->date('d/m/Y'),
                                TextEntry::make('Tipo_ingreso'),
                                TextEntry::make('Tipo_salida')->placeholder('—'),
                                IconEntry::make('Vigente')->boolean(),
                            ]),
                    ]),
                    Tab::make('Docentes')->schema([
                        RepeatableEntry::make('docentes')
                            ->hiddenLabel()
                            ->state(fn (GradoSeccion $record) => $this->filas(
                                'SELECT Docente, Fecha_inicio, Fecha_fin_efectiva, Estado_actual, Motivo_cambio
                                   FROM v_asignacion_docente WHERE ID_gradoseccion = ?
                                  ORDER BY Fecha_inicio DESC',
                                [$record->getKey()],
                            ))
                            ->placeholder('Sin docentes asignados.')
                            ->table([
                                TableColumn::make('Docente'),
                                TableColumn::make('Desde'),
                                TableColumn::make('Hasta'),
                                TableColumn::make('Estado'),
                                TableColumn::make('Motivo'),
                            ])
                            ->schema([
                                TextEntry::make('Docente'),
                                TextEntry::make('Fecha_inicio')->date('d/m/Y'),
                                TextEntry::make('Fecha_fin_efectiva')->date('d/m/Y'),
                                TextEntry::make('Estado_actual')->badge()->color(fn (string $state) => AsignacionesService::color($state)),
                                TextEntry::make('Motivo_cambio')->placeholder('—'),
                            ]),
                    ]),
                    Tab::make('Asistencia')->schema([
                        RepeatableEntry::make('asistencia')
                            ->hiddenLabel()
                            ->state(fn (GradoSeccion $record) => $this->filas(
                                'SELECT Bimestre, Estudiantes, Registros_obligatorios, Presentes, Tardes, Ausentes, Porcentaje_asistencia
                                   FROM v_metricas_asistencia_seccion WHERE ID_gradoseccion = ?
                                  ORDER BY Bimestre',
                                [$record->getKey()],
                            ))
                            ->placeholder('Aún no hay días cerrados con asistencia.')
                            ->table([
                                TableColumn::make('Bimestre'),
                                TableColumn::make('Estudiantes'),
                                TableColumn::make('Registros'),
                                TableColumn::make('Presentes'),
                                TableColumn::make('Tardes'),
                                TableColumn::make('Ausentes'),
                                TableColumn::make('% asistencia'),
                            ])
                            ->schema([
                                TextEntry::make('Bimestre'),
                                TextEntry::make('Estudiantes'),
                                TextEntry::make('Registros_obligatorios'),
                                TextEntry::make('Presentes'),
                                TextEntry::make('Tardes'),
                                TextEntry::make('Ausentes'),
                                TextEntry::make('Porcentaje_asistencia')->suffix(' %'),
                            ]),
                    ]),
                    Tab::make('Actitudinal')->schema([
                        RepeatableEntry::make('actitudinal')
                            ->hiddenLabel()
                            ->state(fn (GradoSeccion $record) => $this->filas(
                                'SELECT r.Bimestre, COUNT(*) AS Estudiantes, ROUND(AVG(r.Punteo_final), 2) AS Promedio,
                                        MIN(r.Punteo_final) AS Minimo, SUM(r.Graves) AS Graves, SUM(r.Reconocimientos) AS Reconocimientos
                                   FROM v_resumen_actitudinal r
                                   JOIN Grado_seccion gs ON gs.ID_gradoseccion = ? AND gs.Anio = r.Anio
                                  WHERE r.ID_estudiante IN (SELECT ID_estudiante FROM Historial_estudiante WHERE ID_gradoseccion = gs.ID_gradoseccion)
                                  GROUP BY r.Bimestre
                                  ORDER BY r.Bimestre',
                                [$record->getKey()],
                            ))
                            ->placeholder('Aún no hay punteos actitudinales.')
                            ->table([
                                TableColumn::make('Bimestre'),
                                TableColumn::make('Estudiantes'),
                                TableColumn::make('Promedio'),
                                TableColumn::make('Mínimo'),
                                TableColumn::make('Graves'),
                                TableColumn::make('Reconocimientos'),
                            ])
                            ->schema([
                                TextEntry::make('Bimestre'),
                                TextEntry::make('Estudiantes'),
                                TextEntry::make('Promedio'),
                                TextEntry::make('Minimo'),
                                TextEntry::make('Graves'),
                                TextEntry::make('Reconocimientos'),
                            ]),
                    ]),
                ]),
            ]);
    }
}
