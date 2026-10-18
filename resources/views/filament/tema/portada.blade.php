{{-- Panel izquierdo del inicio de sesión (App\Filament\Auth\Acceso). --}}
<section class="portada" aria-label="{{ filament()->getBrandName() }}">
    <div class="portada-barra">
        <span>Asistencia / QR</span>
        <span>Portal {{ now()->year }}</span>
    </div>

    <svg class="portada-escudo" viewBox="0 0 32 36" aria-hidden="true">
        <path d="M16 1.5 30 6.5V17c0 8.6-6 15-14 17.5C8 32 2 25.6 2 17V6.5Z" fill="#fffaf0" />
        <path d="M9.5 13.5h13M9.5 19h10M9.5 24.5h6" fill="none" stroke="#4f705c" stroke-width="3" stroke-linecap="square" />
    </svg>

    <div class="portada-cuerpo">
        <div class="portada-cinta" aria-hidden="true">Presente / Presente / Presente</div>
        <p class="portada-antetitulo">Asistencia · Conducta · Analítica</p>
        <p class="portada-titulo">Datos claros. Decisiones a tiempo.</p>
        <p class="portada-texto">Asistencia, convivencia y seguimiento académico en un solo lugar.</p>
    </div>

    <div class="portada-pie" aria-hidden="true">01</div>

    <svg class="portada-chevron" viewBox="0 0 100 100" aria-hidden="true">
        <path d="M92 8 34 50l58 42" fill="none" stroke="currentColor" stroke-width="16" stroke-linejoin="miter" />
    </svg>
</section>
