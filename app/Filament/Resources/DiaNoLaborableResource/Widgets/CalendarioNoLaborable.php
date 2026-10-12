<?php

namespace App\Filament\Resources\DiaNoLaborableResource\Widgets;

use App\Models\DiaNoLaborableJornada;
use App\Models\Jornada;
use App\Services\CalendarioService;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;

/**
 * Calendario mensual de una jornada: días hábiles, días fuera de los
 * bimestres y feriados o suspensiones vigentes.
 */
class CalendarioNoLaborable extends Widget
{
    protected string $view = 'filament.widgets.calendario-no-laborable';

    protected int|string|array $columnSpan = 'full';

    public ?int $jornada = null;

    public string $mes = '';

    public function mount(): void
    {
        $this->jornada ??= Jornada::query()->min('ID_jornada');
        $this->mes = now()->format('Y-m');
    }

    public function mesAnterior(): void
    {
        $this->mes = Carbon::createFromFormat('Y-m-d', "{$this->mes}-01")->subMonth()->format('Y-m');
    }

    public function mesSiguiente(): void
    {
        $this->mes = Carbon::createFromFormat('Y-m-d', "{$this->mes}-01")->addMonth()->format('Y-m');
    }

    #[On('calendario-actualizado')]
    public function actualizar(): void {}

    protected function getViewData(): array
    {
        $inicio = Carbon::createFromFormat('Y-m-d', "{$this->mes}-01")->startOfDay();
        $fin = $inicio->copy()->endOfMonth();

        $diasHabiles = DB::table('Jornada_dia')
            ->where('ID_jornada', $this->jornada)
            ->where('Activo', 1)
            ->pluck('Dia_semana')
            ->map(fn ($d) => (int) $d)
            ->all();

        $bimestres = DB::table('Periodo_jornada')
            ->where('ID_jornada', $this->jornada)
            ->whereNotNull('Fecha_inicio')
            ->whereNotNull('Fecha_fin')
            ->where('Fecha_inicio', '<=', $fin->toDateString())
            ->where('Fecha_fin', '>=', $inicio->toDateString())
            ->get(['Fecha_inicio', 'Fecha_fin']);

        $noLaborables = DiaNoLaborableJornada::query()
            ->where('ID_jornada', $this->jornada)
            ->where('Estado', 1)
            ->whereBetween('Fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->get()
            ->keyBy(fn ($dia) => $dia->Fecha->toDateString());

        $dias = [];
        for ($dia = $inicio->copy(); $dia->lte($fin); $dia->addDay()) {
            $fecha = $dia->toDateString();
            $noLaborable = $noLaborables->get($fecha);

            $dias[] = [
                'numero' => $dia->day,
                'habil' => in_array($dia->dayOfWeekIso, $diasHabiles, true),
                'en_bimestre' => $bimestres->contains(fn ($b) => $fecha >= $b->Fecha_inicio && $fecha <= $b->Fecha_fin),
                'tipo' => $noLaborable?->Tipo,
                'motivo' => $noLaborable?->Motivo,
                'hoy' => $dia->isToday(),
            ];
        }

        return [
            'titulo' => ucfirst($inicio->translatedFormat('F Y')),
            'jornadas' => Jornada::query()->orderBy('ID_jornada')->pluck('Nombre_jornada', 'ID_jornada'),
            'diasSemana' => array_map(fn ($d) => mb_substr($d, 0, 3), CalendarioService::DIAS_SEMANA),
            'huecoInicial' => $inicio->dayOfWeekIso - 1,
            'dias' => $dias,
        ];
    }
}
