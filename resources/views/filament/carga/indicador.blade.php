{{--
    Indicador de carga: un círculo girando con "Cargando…", igual en todas
    las páginas, mientras llega el contenido. Con $cargar = true llama a
    cargar() del componente en cuanto aparece (ver
    App\Filament\Concerns\CargaDiferida).
--}}
@php
    $cargar = $cargar ?? false;
    $texto = $texto ?? 'Cargando…';
@endphp

<div class="carga" role="status" aria-busy="true" aria-live="polite" @if ($cargar) wire:init="cargar" @endif>
    {{ \Filament\Support\generate_loading_indicator_html(size: \Filament\Support\Enums\IconSize::ExtraLarge) }}
    <span>{{ $texto }}</span>
</div>
