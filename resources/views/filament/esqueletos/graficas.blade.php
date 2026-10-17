{{--
    Esqueleto de las tarjetas y gráficas del panel: cajas con barras grises
    mientras Neo4j responde. Con $cargar = true llama a cargar() en cuanto
    aparece (ver App\Filament\Concerns\CargaDiferida).
--}}
@php
    $tarjetas = $tarjetas ?? 8;
    $graficas = $graficas ?? 4;
    $cargar = $cargar ?? false;
@endphp

<div class="esq" role="status" aria-busy="true" aria-live="polite" @if ($cargar) wire:init="cargar" @endif>
    <span class="fi-sr-only">Cargando gráficas…</span>

    @if ($tarjetas > 0)
        <div class="esq-tarjetas esq-tarjetas-4">
            @for ($i = 0; $i < $tarjetas; $i++)
                <div class="esq-caja">
                    <div class="esq-linea esq-corta"></div>
                    <div class="esq-linea esq-cifra"></div>
                    <div class="esq-linea esq-media"></div>
                </div>
            @endfor
        </div>
    @endif

    @if ($graficas > 0)
        <div class="esq-graficas">
            @for ($i = 0; $i < $graficas; $i++)
                <div class="esq-caja">
                    <div class="esq-linea esq-titulo"></div>
                    <div class="esq-barras">
                        @foreach ([55, 80, 40, 95, 65, 75, 50, 85] as $alto)
                            <div class="esq-linea esq-barra" style="height: {{ $alto }}%"></div>
                        @endforeach
                    </div>
                </div>
            @endfor
        </div>
    @endif
</div>
