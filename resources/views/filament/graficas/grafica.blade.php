{{--
    Gráfica de Chart.js con el componente de Filament (el mismo de los
    widgets), dentro de una página. $datos: labels y datasets; $tipo: line,
    bar, doughnut...; $opciones: opciones de Chart.js. Cuando cambian los
    datos cambia el wire:key y la gráfica se vuelve a dibujar.
--}}
@php
    use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
    use Filament\Widgets\View\Components\ChartWidgetComponent;

    $alto = $alto ?? '18rem';
    $vacia = collect($datos['datasets'] ?? [])->every(fn ($d) => array_sum(array_map('floatval', $d['data'] ?? [])) == 0);
@endphp

<x-filament::section :heading="$titulo" :description="$descripcion ?? null" class="grafica">
    @if ($vacia)
        <x-filament::empty-state
            :contained="false"
            :heading="$vacio ?? 'Sin datos para estos filtros'"
            icon="heroicon-o-chart-bar"
            icon-color="gray"
        />
    @else
        <div
            wire:key="grafica-{{ md5(json_encode([$titulo, $tipo, $datos])) }}"
            x-load
            x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
            wire:ignore
            data-chart-type="{{ $tipo }}"
            x-data="chart({
                        cachedData: @js($datos),
                        options: @js(($opciones ?? []) ?: (object) []),
                        type: @js($tipo),
                    })"
            {{
                (new FilamentComponentAttributeBag)
                    ->color(ChartWidgetComponent::class, 'primary')
                    ->class(['fi-wi-chart-frame', 'fi-wi-chart-canvas-ctn', 'fi-wi-chart-frame-no-aspect-ratio'])
            }}
        >
            <canvas
                x-ref="canvas"
                role="img"
                aria-label="{{ $titulo }}"
                style="width: 100%; height: {{ $alto }}; max-height: {{ $alto }}"
            ></canvas>

            <span x-ref="backgroundColorElement" class="fi-wi-chart-bg-color"></span>
            <span x-ref="borderColorElement" class="fi-wi-chart-border-color"></span>
            <span x-ref="gridColorElement" class="fi-wi-chart-grid-color"></span>
            <span x-ref="textColorElement" class="fi-wi-chart-text-color"></span>
        </div>
    @endif
</x-filament::section>
