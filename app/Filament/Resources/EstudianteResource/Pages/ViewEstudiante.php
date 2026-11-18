<?php

namespace App\Filament\Resources\EstudianteResource\Pages;

use App\Filament\Concerns\ConsultaFilas;
use App\Filament\Pages\NuevaIncidencia;
use App\Filament\Resources\EstudianteResource;
use App\Filament\Resources\EstudianteResource\AccionesMatricula;
use App\Models\Estudiante;
use App\Services\CodigoQrService;
use App\Services\MatriculaService;
use App\Support\Suspensiones;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Ficha del estudiante: encabezado con su sección vigente, punteo del
 * bimestre y % de asistencia del año, y pestañas de inscripciones,
 * asistencia, justificaciones, control actitudinal y código QR.
 */
class ViewEstudiante extends ViewRecord
{
    use ConsultaFilas;

    protected static string $resource = EstudianteResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var Estudiante $estudiante */
        $estudiante = $this->getRecord();

        return "{$estudiante->Nombre} {$estudiante->Apellido}";
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('Editar datos'),
            Action::make('incidencia')
                ->label('Registrar incidencia')
                ->icon('heroicon-o-plus-circle')
                ->color('gray')
                ->visible(fn () => NuevaIncidencia::canAccess())
                ->url(fn (Estudiante $record) => NuevaIncidencia::getUrl(['estudiante' => $record->getKey()])),
            ActionGroup::make(AccionesMatricula::todas())
                ->label('Matrícula')
                ->icon('heroicon-m-chevron-down')
                ->button(),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        $matricula = app(MatriculaService::class);

        return $schema
            ->columns(1)
            ->components([
                Section::make()
                    ->columns(['default' => 2, 'lg' => 6])
                    ->components([
                        TextEntry::make('Codigo_personal')->label('Código'),
                        TextEntry::make('Estado')
                            ->badge()
                            ->formatStateUsing(fn (int $state) => $state === 1 ? 'Activo' : 'Inactivo')
                            ->color(fn (int $state) => $state === 1 ? 'success' : 'gray'),
                        TextEntry::make('seccion_vigente')
                            ->label('Sección vigente')
                            ->state(fn (Estudiante $record) => $matricula->vigente($record)?->Grado_seccion_texto)
                            ->placeholder('Sin inscripción')
                            ->columnSpan(2),
                        TextEntry::make('punteo')
                            ->label('Punteo del bimestre')
                            ->state(function (Estudiante $record) use ($matricula) {
                                $vigente = $matricula->vigente($record);

                                return $vigente ? $matricula->punteoActual($record, (int) $vigente->ID_jornada) : null;
                            })
                            ->placeholder('—'),
                        TextEntry::make('asistencia_anio')
                            ->label('Asistencia '.now()->year)
                            ->state(fn (Estudiante $record) => $matricula->porcentajeAsistencia($record, (int) now()->year))
                            ->suffix(' %')
                            ->placeholder('Sin días cerrados'),
                    ]),
                Tabs::make()->tabs([
                    Tab::make('Inscripciones')->schema([
                        RepeatableEntry::make('inscripciones')
                            ->hiddenLabel()
                            ->state(fn (Estudiante $record) => $this->filas(
                                'SELECT Grado_seccion_texto, Nombre_jornada, Fecha_inicio, Fecha_fin_efectiva, Tipo_ingreso,
                                        CONCAT_WS(\': \', Tipo_salida, Motivo_salida) AS Salida, Vigente
                                   FROM v_historial_estudiante WHERE ID_estudiante = ?
                                  ORDER BY Fecha_inicio DESC, ID_historial DESC',
                                [$record->getKey()],
                            ))
                            ->placeholder('Nunca ha sido inscrito.')
                            ->table([
                                TableColumn::make('Sección'),
                                TableColumn::make('Jornada'),
                                TableColumn::make('Desde'),
                                TableColumn::make('Hasta'),
                                TableColumn::make('Ingreso'),
                                TableColumn::make('Salida'),
                                TableColumn::make('Vigente'),
                            ])
                            ->schema([
                                TextEntry::make('Grado_seccion_texto'),
                                TextEntry::make('Nombre_jornada'),
                                TextEntry::make('Fecha_inicio')->date('d/m/Y'),
                                TextEntry::make('Fecha_fin_efectiva')->date('d/m/Y'),
                                TextEntry::make('Tipo_ingreso'),
                                TextEntry::make('Salida')->placeholder('—'),
                                IconEntry::make('Vigente')->boolean(),
                            ]),
                    ]),
                    Tab::make('Asistencia')->schema([
                        RepeatableEntry::make('metricas')
                            ->label('Por bimestre (días cerrados, sin feriados ni días de suspensión)')
                            ->state(fn (Estudiante $record) => $this->filas(
                                'SELECT Anio, Bimestre, Dias_obligatorios, Presentes, Tardes, Ausentes, Presentes_por_justificacion, Porcentaje_asistencia
                                   FROM v_metricas_asistencia_estudiante WHERE ID_estudiante = ?
                                  ORDER BY Anio DESC, Bimestre',
                                [$record->getKey()],
                            ))
                            ->placeholder('Aún no hay días cerrados con asistencia.')
                            ->table([
                                TableColumn::make('Año'),
                                TableColumn::make('Bimestre'),
                                TableColumn::make('Días'),
                                TableColumn::make('Presentes'),
                                TableColumn::make('Tardes'),
                                TableColumn::make('Ausentes'),
                                TableColumn::make('Por justificación'),
                                TableColumn::make('% asistencia'),
                            ])
                            ->schema([
                                TextEntry::make('Anio'),
                                TextEntry::make('Bimestre'),
                                TextEntry::make('Dias_obligatorios'),
                                TextEntry::make('Presentes'),
                                TextEntry::make('Tardes'),
                                TextEntry::make('Ausentes'),
                                TextEntry::make('Presentes_por_justificacion'),
                                TextEntry::make('Porcentaje_asistencia')->suffix(' %'),
                            ]),
                        RepeatableEntry::make('registros')
                            ->label('Últimos registros')
                            ->state(fn (Estudiante $record) => $this->filas(
                                'SELECT Fecha, Hora, Nombre_estado, Metodo_registro, Justificada, Dia_cerrado
                                   FROM v_asistencia_detalle WHERE ID_estudiante = ?
                                  ORDER BY Fecha DESC LIMIT 30',
                                [$record->getKey()],
                            ))
                            ->placeholder('Sin registros de asistencia.')
                            ->table([
                                TableColumn::make('Fecha'),
                                TableColumn::make('Hora'),
                                TableColumn::make('Estado'),
                                TableColumn::make('Método'),
                                TableColumn::make('Justificada'),
                                TableColumn::make('Día cerrado'),
                            ])
                            ->schema([
                                TextEntry::make('Fecha')->date('D d/m/Y'),
                                TextEntry::make('Hora')->time('H:i')->placeholder('—'),
                                TextEntry::make('Nombre_estado')->badge()->color(fn (string $state) => Suspensiones::colorEstado($state)),
                                TextEntry::make('Metodo_registro'),
                                IconEntry::make('Justificada')->boolean(),
                                IconEntry::make('Dia_cerrado')->boolean(),
                            ]),
                    ]),
                    Tab::make('Suspensiones y permisos')->schema([
                        RepeatableEntry::make('suspensiones')
                            ->hiddenLabel()
                            ->state(fn (Estudiante $record) => $this->filas(
                                'SELECT IF(Tipo = \'Justificada\', CONCAT(\'Permiso: \', Motivo), \'Disciplinaria\') AS Tipo_texto,
                                        Fecha_inicio, Fecha_fin, Dias_lectivos, CONCAT(Bimestre, \' de \', Anio) AS Bimestre_texto, Estado_actual, Comentario,
                                        Categoria_incidencia, Usuario_registro, Motivo_levantamiento
                                   FROM v_suspension_estudiante WHERE ID_estudiante = ?
                                  ORDER BY Fecha_inicio DESC, ID_suspension DESC',
                                [$record->getKey()],
                            ))
                            ->placeholder('Nunca ha sido suspendido ni ha tenido permisos justificados.')
                            ->table([
                                TableColumn::make('Tipo'),
                                TableColumn::make('Desde'),
                                TableColumn::make('Hasta'),
                                TableColumn::make('Días lectivos'),
                                TableColumn::make('Bimestre'),
                                TableColumn::make('Estado'),
                                TableColumn::make('Comentario'),
                                TableColumn::make('Incidencia'),
                                TableColumn::make('Levantada'),
                            ])
                            ->schema([
                                TextEntry::make('Tipo_texto'),
                                TextEntry::make('Fecha_inicio')->date('d/m/Y'),
                                TextEntry::make('Fecha_fin')->date('d/m/Y'),
                                TextEntry::make('Dias_lectivos'),
                                TextEntry::make('Bimestre_texto'),
                                TextEntry::make('Estado_actual')->badge()->color(fn (string $state) => Suspensiones::colorSuspension($state)),
                                TextEntry::make('Comentario')->limit(80),
                                TextEntry::make('Categoria_incidencia')->placeholder('—'),
                                TextEntry::make('Motivo_levantamiento')->placeholder('—')->limit(60),
                            ]),
                    ]),
                    Tab::make('Justificaciones')->schema([
                        RepeatableEntry::make('justificaciones')
                            ->hiddenLabel()
                            ->state(fn (Estudiante $record) => $this->filas(
                                "SELECT a.Fecha, ji.Tipo_justificacion, ji.Descripcion,
                                        ELT(ji.Estado_justificacion, 'Pendiente', 'Aprobada', 'Rechazada') AS Estado,
                                        ji.Fecha_registro, ji.Usuario_resolucion, ji.Comentario_resolucion
                                   FROM Justificacion_inasistencia ji
                                   JOIN Asistencia a ON a.ID_asistencia = ji.ID_asistencia
                                  WHERE a.ID_estudiante = ?
                                  ORDER BY ji.Fecha_registro DESC",
                                [$record->getKey()],
                            ))
                            ->placeholder('Sin justificaciones.')
                            ->table([
                                TableColumn::make('Fecha'),
                                TableColumn::make('Tipo'),
                                TableColumn::make('Descripción'),
                                TableColumn::make('Estado'),
                                TableColumn::make('Resolvió'),
                                TableColumn::make('Comentario'),
                            ])
                            ->schema([
                                TextEntry::make('Fecha')->date('d/m/Y'),
                                TextEntry::make('Tipo_justificacion'),
                                TextEntry::make('Descripcion')->limit(80),
                                TextEntry::make('Estado')->badge()->color(fn (string $state) => match ($state) {
                                    'Aprobada' => 'success',
                                    'Rechazada' => 'danger',
                                    default => 'warning',
                                }),
                                TextEntry::make('Usuario_resolucion')->placeholder('—'),
                                TextEntry::make('Comentario_resolucion')->placeholder('—'),
                            ]),
                    ]),
                    Tab::make('Actitudinal')->schema([
                        RepeatableEntry::make('punteos')
                            ->label('Punteo por bimestre')
                            ->state(fn (Estudiante $record) => $this->filas(
                                'SELECT Anio, Bimestre, Punteo_final, Total_sumado, Total_restado, Incidencias_aplicadas, Graves
                                   FROM v_resumen_actitudinal WHERE ID_estudiante = ?
                                  ORDER BY Anio DESC, Bimestre',
                                [$record->getKey()],
                            ))
                            ->placeholder('Aún no tiene punteos actitudinales.')
                            ->table([
                                TableColumn::make('Año'),
                                TableColumn::make('Bimestre'),
                                TableColumn::make('Punteo'),
                                TableColumn::make('Sumado'),
                                TableColumn::make('Restado'),
                                TableColumn::make('Incidencias'),
                                TableColumn::make('Graves'),
                            ])
                            ->schema([
                                TextEntry::make('Anio'),
                                TextEntry::make('Bimestre'),
                                TextEntry::make('Punteo_final'),
                                TextEntry::make('Total_sumado'),
                                TextEntry::make('Total_restado'),
                                TextEntry::make('Incidencias_aplicadas'),
                                TextEntry::make('Graves'),
                            ]),
                        RepeatableEntry::make('bitacora')
                            ->label('Bitácora')
                            ->state(fn (Estudiante $record) => $this->filas(
                                'SELECT b.Fecha_movimiento, b.Tipo_movimiento, b.Puntos, b.Punteo_anterior, b.Punteo_nuevo, b.Comentario, b.Usuario_responsable
                                   FROM Bitacora_actitudinal b
                                   JOIN Actitudinal_est a ON a.ID_actitudinal = b.ID_actitudinal
                                  WHERE a.ID_estudiante = ?
                                  ORDER BY b.Fecha_movimiento DESC',
                                [$record->getKey()],
                            ))
                            ->placeholder('Sin movimientos.')
                            ->table([
                                TableColumn::make('Fecha'),
                                TableColumn::make('Movimiento'),
                                TableColumn::make('Puntos'),
                                TableColumn::make('Antes'),
                                TableColumn::make('Después'),
                                TableColumn::make('Comentario'),
                                TableColumn::make('Responsable'),
                            ])
                            ->schema([
                                TextEntry::make('Fecha_movimiento')->dateTime('d/m/Y H:i'),
                                TextEntry::make('Tipo_movimiento')->badge()->color(fn (string $state) => $state === 'SUMA' ? 'success' : 'danger'),
                                TextEntry::make('Puntos'),
                                TextEntry::make('Punteo_anterior'),
                                TextEntry::make('Punteo_nuevo'),
                                TextEntry::make('Comentario')->limit(80),
                                TextEntry::make('Usuario_responsable'),
                            ]),
                    ]),
                    Tab::make('Código QR')->schema([
                        TextEntry::make('codigo_qr')
                            ->hiddenLabel()
                            ->state(fn (Estudiante $record) => new HtmlString(
                                '<div style="width: 12rem; height: 12rem; padding: .5rem; background: #fff; border-radius: .5rem;">'
                                .app(CodigoQrService::class)->svg($record->Codigo_personal).'</div>'
                            )),
                        TextEntry::make('Codigo_personal')
                            ->label('Contenido del código')
                            ->fontFamily('mono')
                            ->helperText('El código QR solo lleva el código personal. Si el código cambia, hay que imprimirlo de nuevo.'),
                        Actions::make([
                            Action::make('imprimirQr')
                                ->label('Imprimir código')
                                ->icon('heroicon-o-printer')
                                ->color('gray')
                                ->url(fn (Estudiante $record) => route('filament.admin.qr.estudiante', $record), shouldOpenInNewTab: true),
                            Action::make('descargarQr')
                                ->label('Descargar PNG')
                                ->icon('heroicon-o-arrow-down-tray')
                                ->color('gray')
                                ->url(fn (Estudiante $record) => route('filament.admin.qr.estudiante.descargar', $record))
                                ->extraAttributes(['download' => true]),
                        ]),
                    ]),
                ]),
            ]);
    }
}
