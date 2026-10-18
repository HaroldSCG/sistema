<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Calendario · {{ $titulo }}</x-slot>

        <x-slot name="afterHeader">
            <div style="display: flex; gap: .5rem; align-items: center;">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="jornada">
                        @foreach ($jornadas as $id => $nombre)
                            <option value="{{ $id }}">{{ $nombre }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <x-filament::icon-button icon="heroicon-m-chevron-left" wire:click="mesAnterior" label="Mes anterior" />
                <x-filament::icon-button icon="heroicon-m-chevron-right" wire:click="mesSiguiente" label="Mes siguiente" />
            </div>
        </x-slot>

        <div class="calendario">
            @foreach ($diasSemana as $nombre)
                <div class="calendario-nombre">{{ $nombre }}</div>
            @endforeach

            @for ($i = 0; $i < $huecoInicial; $i++)
                <div></div>
            @endfor

            @foreach ($dias as $dia)
                <div
                    title="{{ $dia['motivo'] ?? ($dia['habil'] ? ($dia['en_bimestre'] ? 'Día lectivo' : 'Fuera de los bimestres') : 'No es día hábil de la jornada') }}"
                    @class([
                        'calendario-dia',
                        'es-feriado' => $dia['tipo'] === 'FERIADO',
                        'es-suspension' => $dia['tipo'] === 'SUSPENSION',
                        'es-lectivo' => ! in_array($dia['tipo'], ['FERIADO', 'SUSPENSION'], true) && $dia['habil'] && $dia['en_bimestre'],
                        'es-inhabil' => ! ($dia['habil'] && $dia['en_bimestre']),
                        'es-hoy' => $dia['hoy'],
                    ])
                >
                    <div class="calendario-numero">{{ $dia['numero'] }}</div>
                    @if ($dia['motivo'])
                        <div class="calendario-motivo">{{ $dia['motivo'] }}</div>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="calendario-leyenda">
            <span><span class="calendario-muestra es-lectivo"></span> Lectivo</span>
            <span><span class="calendario-muestra es-feriado"></span> Feriado</span>
            <span><span class="calendario-muestra es-suspension"></span> Suspensión</span>
            <span>Atenuado: no es día hábil o está fuera de los bimestres</span>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
