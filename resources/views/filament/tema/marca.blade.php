{{-- Logo del panel: escudo con tres líneas de lista y el nombre del sistema. --}}
<span class="marca">
    <svg class="marca-escudo" viewBox="0 0 32 36" aria-hidden="true">
        <path class="marca-escudo-fondo" d="M16 1.5 30 6.5V17c0 8.6-6 15-14 17.5C8 32 2 25.6 2 17V6.5Z" />
        <path class="marca-escudo-lineas" d="M9.5 13.5h13M9.5 19h10M9.5 24.5h6" fill="none" stroke-width="3" stroke-linecap="square" />
    </svg>
    <span class="marca-nombre">{{ filament()->getBrandName() }}</span>
</span>
