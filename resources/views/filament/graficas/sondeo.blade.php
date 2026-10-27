{{--
    Vuelve a dibujar el panel cada tanto: cada minuto si no hay Reverb y,
    con Reverb, cada cinco como respaldo por si se perdió un aviso.
--}}
<div wire:poll.{{ $segundos }}s="actualizarEnVivo" class="hidden" aria-hidden="true"></div>
