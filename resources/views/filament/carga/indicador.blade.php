{{--
    Indicador de carga: un círculo girando con "Cargando…", igual en todas
    las páginas, mientras llega el contenido. Con $cargar = true llama a
    cargar() del componente en cuanto aparece (ver
    App\Filament\Concerns\CargaDiferida).
--}}
@php
    $cargar = $cargar ?? false;
 //   $texto = $texto ?? 'Cargando Datos...';
    $posibletexto= ['Cargando informacion...', 
    'Inventandose datos...', 
    'Blah blah blah...', 
    'Reportandole al Director...', 
    'Hablando con un adulto responsable...', 
    'Haciendolo a ultima hora...', 
    'Nadie creerá que viste este mensaje...',
    'Esperando que algo suceda...',
    'Ajua...',
    'Limpiando el desorden...',
    'Esperando pacientemente...',
    'Casi listo...',
    'Hay que limpiar el salon de profes...',
    'Reflexionando en mis decisiones en la vida...'];
    $juan= array_rand($posibletexto);
    $texto = $posibletexto[$juan];


    $anguloInicial = mt_rand(-15, 15);
    $retardo = mt_rand(0, 2000);

@endphp


<style>
    @keyframes hotlineSway {
        0% {
            transform: rotate(-5deg) translateY(-2px);
        }
        50% {
            transform: rotate(5deg) translateY(2px);
        }
        100% {
            transform: rotate(-5deg) translateY(-2px);
        }
    }

    .hotline-group {
        display: inline-flex;
        flex-direction: column;
        align-items: center;
        transform-origin: center;
        animation: hotlineSway 2.5s ease-in-out infinite;
    }

    .hotline-text {
        display: inline-block;
        text-align: center;
    }

    .carga {
        display: flex;
        justify-content: center;
        align-items: center;
        text-align: center;
    }
.hotline-loader {
    width: 100px;
    height: 100px;
    object-fit: contain;
}

</style>

<div
    class="carga"
    role="status"
    aria-busy="true"
    aria-live="polite"
    @if ($cargar) wire:init="cargar" @endif>
    <div
        class="hotline-group"
        style="animation-delay: -{{ $retardo }}ms;">
            <img
        src="{{ asset('/curi_anim.gif') }}"
        alt="Cargando..."
        class="hotline-loader">
 {{-- {{ \Filament\Support\generate_loading_indicator_html(size: \Filament\Support\Enums\IconSize::ExtraLarge) }} --}}       
        <span>
            {{ $texto }}
        </span>
    </div>
</div>
