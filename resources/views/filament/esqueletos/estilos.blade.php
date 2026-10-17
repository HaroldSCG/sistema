<style>
    .esq { display: grid; gap: 1.5rem; }
    .esq-tarjetas { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); }
    .esq-caja {
        display: grid; gap: 1rem; padding: 1.5rem; border-radius: 0.75rem;
        background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / 0.05); outline: 1px solid rgb(3 7 18 / 0.05);
    }
    .esq-fila { display: grid; gap: 1.5rem; grid-template-columns: 2fr 3fr 1fr; }
    .esq-linea {
        height: 0.75rem; border-radius: 9999px;
        background: linear-gradient(90deg, rgb(229 231 235) 25%, rgb(243 244 246) 50%, rgb(229 231 235) 75%);
        background-size: 200% 100%;
        animation: esq-brillo 1.4s ease-in-out infinite;
    }
    .esq-corta { width: 40%; }
    .esq-cifra { height: 1.75rem; width: 30%; }
    .esq-titulo { height: 1rem; width: 25%; }
    .esq-media { width: 65%; }
    .esq-tarjetas-4 { grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); }
    .esq-graficas { display: grid; gap: 1.5rem; grid-template-columns: 1fr; }
    @media (min-width: 64rem) { .esq-graficas { grid-template-columns: 2fr 1fr; } }
    .esq-barras { display: flex; align-items: flex-end; gap: 0.75rem; height: 14rem; }
    .esq-barra { flex: 1; height: auto; border-radius: 0.375rem 0.375rem 0 0; }
    .esq-cargando { opacity: 0.45; pointer-events: none; transition: opacity 0.2s; animation: esq-pulso 1.4s ease-in-out infinite; }
    @keyframes esq-pulso { 50% { opacity: 0.3; } }
    .esq-encabezado { height: 1.75rem; width: 18rem; max-width: 60%; margin-bottom: 2rem; }
    .dark .esq-caja { background: rgb(17 24 39); outline-color: rgb(255 255 255 / 0.1); }
    .dark .esq-linea { background-image: linear-gradient(90deg, rgb(255 255 255 / 0.06) 25%, rgb(255 255 255 / 0.12) 50%, rgb(255 255 255 / 0.06) 75%); }
    @keyframes esq-brillo { from { background-position: 100% 0; } to { background-position: -100% 0; } }
    @media (prefers-reduced-motion: reduce) { .esq-linea, .esq-cargando { animation: none; } }

    /* Mientras se abre otra página del panel. */
    .esq-pagina { display: none; padding-block: 2rem; }
    html.navegando .fi-main > :not(.esq-pagina) { display: none !important; }
    html.navegando .esq-pagina { display: block; }
</style>
