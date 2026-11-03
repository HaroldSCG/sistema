
{{-- Panel izquierdo del inicio de sesión (App\Filament\Auth\Acceso). --}}
<section class="portada" aria-label="{{ filament()->getBrandName() }}">
    <div class="portada-barra">
        <span>Asistencia / QR</span>
        <span>Portal {{ now()->year }}, {{ now()->monthName }}, {{now()->day }}</span>
    </div>

    <img
        class="portada-escudo"
        src="{{ asset('logo.png') }}"
        alt="Logo del sistema"
    />

    <div class="portada-cuerpo">
        <div class="portada-cinta" aria-hidden="true">
            Presente / Ausente / Tarde / Sample Text
        </div>

        <p class="portada-antetitulo">
            Asistencia · Conducta · Analítica
        </p>
        <p class="portada-texto">
            Bienvenido al...
        </p>
        <p class="portada-titulo">
            Instituto Tecnologico Vocacional.
        </p>

        <p class="portada-texto">
            Asistencia, convivencia y seguimiento académico en un solo lugar.
        </p>

    </div>

    <div class="portada-pie" aria-hidden="true">6 7</div>

    <svg class="portada-chevron" viewBox="0 0 100 100" aria-hidden="true">
        <path
            d="M92 8 34 50l58 42"
            fill="none"
            stroke="currentColor"
            stroke-width="16"
            stroke-linejoin="miter"
        />
    </svg>
</section>

