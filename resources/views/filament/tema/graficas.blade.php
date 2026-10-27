{{--
    Colores de las gráficas según el tema. Los datasets traen variables
    (backgroundColor: 'var(--g-1)', ver App\Services\GraficasService) y este
    complemento de Chart.js las cambia por el color del modo claro u oscuro
    antes de cada dibujo; así, al cambiar de tema, las gráficas se recolorean
    con las paletas de public/css/tema/asistencia.css. Tiene que cargarse
    antes que el componente de gráficas de Filament, que lo registra.
--}}
<script>
    (() => {
        const PROPIEDADES = ['backgroundColor', 'borderColor', 'pointBackgroundColor', 'pointBorderColor', 'hoverBackgroundColor', 'hoverBorderColor']
        const tieneVariable = (valor) => (Array.isArray(valor) ? valor.some(tieneVariable) : typeof valor === 'string' && valor.includes('var(--'))
        const resolver = (valor, estilos) => {
            if (Array.isArray(valor)) {
                return valor.map((v) => resolver(v, estilos))
            }

            if (typeof valor !== 'string' || ! valor.startsWith('var(--')) {
                return valor
            }

            return estilos.getPropertyValue(valor.slice(4, -1).trim()).trim() || valor
        }

        const temaAsistencia = {
            id: 'temaAsistencia',
            beforeUpdate(chart) {
                const estilos = getComputedStyle(chart.canvas)
                const tipo = chart.config.type

                for (const dataset of chart.data?.datasets ?? []) {
                    dataset.temaOriginal ??= {}

                    for (const propiedad of PROPIEDADES) {
                        if (! (propiedad in dataset.temaOriginal) && tieneVariable(dataset[propiedad])) {
                            dataset.temaOriginal[propiedad] = dataset[propiedad]
                        }

                        if (propiedad in dataset.temaOriginal) {
                            dataset[propiedad] = resolver(dataset.temaOriginal[propiedad], estilos)
                        }
                    }

                    // Barras: separadas por una línea del color de la tarjeta, no por un borde oscuro.
                    if (tipo === 'bar' && dataset.temaOriginal.borderColor === dataset.temaOriginal.backgroundColor) {
                        dataset.borderColor = resolver('var(--t-superficie)', estilos)
                        dataset.hoverBorderColor = dataset.borderColor
                    }
                }

                const opciones = chart.config.options ?? {}

                const mono = (estilos.getPropertyValue('--mono-font-family').trim() || 'ui-monospace') + ', monospace'

                for (const eje of Object.values(opciones.scales ?? {})) {
                    eje.ticks ??= {}
                    eje.ticks.font ??= {}
                    eje.ticks.font.family ??= mono
                }

                opciones.plugins ??= {}
                opciones.plugins.tooltip ??= {}
                opciones.plugins.tooltip.cornerRadius = 2
                opciones.plugins.tooltip.backgroundColor = resolver('var(--t-tinta)', estilos)
                opciones.plugins.tooltip.titleColor = resolver('var(--t-superficie)', estilos)
                opciones.plugins.tooltip.bodyColor = resolver('var(--t-superficie)', estilos)
            },
        }

        window.filamentChartJsGlobalPlugins = [...(window.filamentChartJsGlobalPlugins ?? []), temaAsistencia]
    })()
</script>
