<style>
    .carga {
        display: flex; flex-direction: column; align-items: center; justify-content: center;
        gap: 0.75rem; min-height: 16rem; font-size: 0.875rem; color: rgb(107 114 128);
    }
    .carga .fi-loading-indicator { color: var(--primary-500); }
    .dark .carga { color: rgb(156 163 175); }

    /* Lo que se está actualizando (por ejemplo, al cambiar un filtro) se atenúa. */
    .carga-atenuada { opacity: 0.5; pointer-events: none; transition: opacity 0.2s; }

    /* Mientras se abre otra página del panel. */
    .carga-pagina { display: none; }
    html.navegando .fi-main > :not(.carga-pagina) { display: none !important; }
    html.navegando .carga-pagina { display: block; }
    html.navegando .carga-pagina .carga { min-height: 60vh; }
</style>
