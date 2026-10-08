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

        <div style="display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: .25rem; font-size: .875rem;">
            @foreach ($diasSemana as $nombre)
                <div style="text-align: center; font-weight: 600; opacity: .7; padding: .25rem 0;">{{ $nombre }}</div>
            @endforeach

            @for ($i = 0; $i < $huecoInicial; $i++)
                <div></div>
            @endfor

            @foreach ($dias as $dia)
                @php
                    $fondo = match (true) {
                        $dia['tipo'] === 'FERIADO' => 'rgba(59, 130, 246, .25)',
                        $dia['tipo'] === 'SUSPENSION' => 'rgba(245, 158, 11, .30)',
                        $dia['habil'] && $dia['en_bimestre'] => 'rgba(34, 197, 94, .12)',
                        default => 'transparent',
                    };
                    $opacidad = $dia['habil'] && $dia['en_bimestre'] ? 1 : .45;
                @endphp
                <div
                    title="{{ $dia['motivo'] ?? ($dia['habil'] ? ($dia['en_bimestre'] ? 'Día lectivo' : 'Fuera de los bimestres') : 'No es día hábil de la jornada') }}"
                    style="min-height: 3.25rem; padding: .25rem .375rem; border-radius: .375rem; background: {{ $fondo }}; opacity: {{ $opacidad }}; {{ $dia['hoy'] ? 'outline: 2px solid rgba(245, 158, 11, .9);' : 'outline: 1px solid rgba(127, 127, 127, .2);' }}"
                >
                    <div style="font-weight: 600;">{{ $dia['numero'] }}</div>
                    @if ($dia['motivo'])
                        <div style="font-size: .7rem; line-height: 1.1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ $dia['motivo'] }}</div>
                    @endif
                </div>
            @endforeach
        </div>

        <div style="display: flex; flex-wrap: wrap; gap: 1rem; margin-top: .75rem; font-size: .75rem; opacity: .8;">
            <span><span style="display: inline-block; width: .75rem; height: .75rem; border-radius: .2rem; background: rgba(34, 197, 94, .3);"></span> Lectivo</span>
            <span><span style="display: inline-block; width: .75rem; height: .75rem; border-radius: .2rem; background: rgba(59, 130, 246, .45);"></span> Feriado</span>
            <span><span style="display: inline-block; width: .75rem; height: .75rem; border-radius: .2rem; background: rgba(245, 158, 11, .5);"></span> Suspensión</span>
            <span style="opacity: .6;">Atenuado: no es día hábil o está fuera de los bimestres</span>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
