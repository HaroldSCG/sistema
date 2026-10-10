<?php

namespace App\Filament\Resources\EstudianteResource\Pages;

use App\Filament\Pages\CargaEstudiantes;
use App\Filament\Pages\InscripcionMasiva;
use App\Filament\Resources\EstudianteResource;
use App\Models\User;
use App\Support\Alcance;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEstudiantes extends ListRecords
{
    protected static string $resource = EstudianteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('cargaExcel')
                ->label('Cargar desde Excel')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->url(CargaEstudiantes::getUrl())
                ->visible(fn () => CargaEstudiantes::canAccess()),
            Action::make('masiva')
                ->label('Inscripción masiva')
                ->icon('heroicon-o-queue-list')
                ->color('gray')
                ->url(InscripcionMasiva::getUrl())
                ->visible(fn () => InscripcionMasiva::canAccess()),
            Action::make('codigosQr')
                ->label('Imprimir códigos QR')
                ->icon('heroicon-o-qr-code')
                ->color('gray')
                ->visible(fn () => ($seccion = $this->seccionFiltrada()) && Alcance::veSeccion(User::actual(), $seccion))
                ->url(fn () => route('filament.admin.qr.seccion', $this->seccionFiltrada()), shouldOpenInNewTab: true),
        ];
    }

    /** Sección del filtro "Sección vigente": con ella se imprimen los códigos de sus inscritos. */
    protected function seccionFiltrada(): ?int
    {
        $seccion = $this->tableFilters['seccion']['value'] ?? null;

        return filled($seccion) ? (int) $seccion : null;
    }
}
