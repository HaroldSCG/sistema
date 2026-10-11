{{--
    Esqueleto de la página siguiente: se muestra en lugar del contenido desde
    que se hace clic en un enlace del panel hasta que llega la otra página.
--}}
<div class="esq-pagina" aria-hidden="true">
    <div class="esq-linea esq-encabezado"></div>
    @include('filament.esqueletos.bloques', ['tarjetas' => 3, 'filas' => 8])
</div>
