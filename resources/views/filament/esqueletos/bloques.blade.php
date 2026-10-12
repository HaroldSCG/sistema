{{--
    Esqueleto de carga: tarjetas y filas grises con brillo mientras llega el
    contenido real. Con $cargar = true llama a cargar() del componente en
    cuanto aparece (ver App\Filament\Concerns\CargaDiferida).
--}}
@php
    $tarjetas = $tarjetas ?? 0;
    $filas = $filas ?? 6;
    $cargar = $cargar ?? false;
@endphp

<div
    class="esq"
    role="status"
    aria-busy="true"
    aria-live="polite"
    @if ($cargar) wire:init="cargar" @endif
>
    <span class="fi-sr-only">Cargando…</span>

    @if ($tarjetas > 0)
        <div class="esq-tarjetas">
            @for ($i = 0; $i < $tarjetas; $i++)
                <div class="esq-caja">
                    <div class="esq-linea esq-corta"></div>
                    <div class="esq-linea esq-cifra"></div>
                </div>
            @endfor
        </div>
    @endif

    @if ($filas > 0)
        <div class="esq-caja">
            <div class="esq-linea esq-titulo"></div>
            @for ($i = 0; $i < $filas; $i++)
                <div class="esq-fila">
                    <div class="esq-linea"></div>
                    <div class="esq-linea"></div>
                    <div class="esq-linea esq-corta"></div>
                </div>
            @endfor
        </div>
    @endif
</div>
