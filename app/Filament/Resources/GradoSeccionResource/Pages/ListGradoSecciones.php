<?php

namespace App\Filament\Resources\GradoSeccionResource\Pages;

use App\Filament\Resources\GradoSeccionResource;
use App\Models\CicloEscolar;
use App\Models\GradoSeccion;
use App\Services\SeccionesService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;

class ListGradoSecciones extends ListRecords
{
    protected static string $resource = GradoSeccionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('copiar')
                ->label('Copiar secciones al año siguiente')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->visible(fn () => GradoSeccionResource::canCreate())
                ->modalDescription('Crea en el año destino las mismas secciones (nivel, grado, sección, jornada y carrera). No copia docentes ni estudiantes; omite las que ya existen y las de carreras inactivas.')
                ->modalSubmitActionLabel('Copiar')
                ->fillForm(function () {
                    $origen = GradoSeccion::query()->max('Anio');
                    $destino = $origen && CicloEscolar::query()->whereKey($origen + 1)->exists() ? $origen + 1 : null;

                    return ['origen' => $origen, 'destino' => $destino];
                })
                ->schema([
                    Select::make('origen')
                        ->label('Copiar desde')
                        ->options(fn () => GradoSeccion::query()->distinct()->orderByDesc('Anio')->pluck('Anio', 'Anio')->all())
                        ->required()
                        ->live(),
                    Select::make('destino')
                        ->label('Hacia el año')
                        ->options(fn (Get $get) => CicloEscolar::query()
                            ->when($get('origen'), fn ($q, $origen) => $q->where('Anio', '>', $origen))
                            ->orderBy('Anio')
                            ->pluck('Anio', 'Anio')
                            ->all())
                        ->helperText('El año destino debe existir en Años académicos.')
                        ->required(),
                ])
                ->action(function (array $data) {
                    $resultado = app(SeccionesService::class)->copiarAlAnio((int) $data['origen'], (int) $data['destino']);

                    $detalle = [];
                    if ($resultado['existentes'] > 0) {
                        $detalle[] = "{$resultado['existentes']} ya existían";
                    }
                    if ($resultado['carrera_inactiva'] > 0) {
                        $detalle[] = "{$resultado['carrera_inactiva']} omitidas por carrera inactiva";
                    }

                    Notification::make()
                        ->title("Se crearon {$resultado['creadas']} secciones en {$data['destino']}")
                        ->body($detalle ? ucfirst(implode('; ', $detalle)).'.' : null)
                        ->success()
                        ->send();
                }),
        ];
    }
}
