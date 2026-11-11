{{--
    Muestra el indicador de carga al navegar dentro del panel:
    con los enlaces de Livewire (modo SPA) y con los enlaces normales.
--}}
<script data-navigate-once>
    (() => {
        const raiz = document.documentElement
        const mostrar = () => raiz.classList.add('navegando')
        const ocultar = () => raiz.classList.remove('navegando')

        document.addEventListener('livewire:navigate', mostrar)
        document.addEventListener('livewire:navigated', ocultar)
        window.addEventListener('pageshow', ocultar)

        document.addEventListener('click', (evento) => {
            const enlace = evento.target.closest('a[href]')

            if (! enlace || evento.defaultPrevented || evento.button !== 0
                || evento.metaKey || evento.ctrlKey || evento.shiftKey || evento.altKey
                || enlace.target || enlace.hasAttribute('download')
                || enlace.hasAttribute('wire:navigate') || enlace.hasAttribute('wire:navigate.hover')) {
                return
            }

            const destino = new URL(enlace.href, location.href)

            if (destino.origin !== location.origin
                || ! destino.pathname.startsWith(@js('/'.filament()->getCurrentPanel()->getPath()))
                || (destino.pathname === location.pathname && destino.search === location.search)
                // Descargas (Excel de reportes, respaldos): la página no cambia y el indicador no se quitaría.
                || /\/(excel|descargar)$/.test(destino.pathname)) {
                return
            }

            mostrar()
        })
    })()
</script>
