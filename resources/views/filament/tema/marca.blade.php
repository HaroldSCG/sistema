
{{-- Logo del panel: imagen PNG y nombre del sistema. --}}
<span class="marca">
    <img
        class="marca-escudo"
        src="{{ asset('/logo.png') }}"
        alt="Logo del sistema"
    />

    <span class="marca-nombre">
        {{ filament()->getBrandName() }}
    </span>
</span>
