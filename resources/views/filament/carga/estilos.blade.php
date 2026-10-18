<style>
    /* Colores y letras del tema (public/css/tema/asistencia.css). */
    .carga {
        display: flex; flex-direction: column; align-items: center; justify-content: center;
        gap: 0.75rem; min-height: 16rem; color: var(--t-tinta-2);
        font-family: var(--mono-font-family), ui-monospace, monospace;
        font-size: 0.8125rem; letter-spacing: 0.06em; text-transform: uppercase;
    }
    .carga .fi-loading-indicator { color: var(--t-marca); }

    /* Lo que se está actualizando (por ejemplo, al cambiar un filtro) se atenúa. */
    .carga-atenuada { opacity: 0.5; pointer-events: none; transition: opacity 0.2s; }

    /* Mientras se abre otra página del panel. */
    .carga-pagina { display: none; }
    html.navegando .fi-main > :not(.carga-pagina) { display: none !important; }
    html.navegando .carga-pagina { display: block; }
    html.navegando .carga-pagina .carga { min-height: 60vh; }
</style>
