{{--
    Reporte de Reportes > Exportar reportes, en hojas del tamaño elegido.
    El servidor deja los bloques en #fuente (encabezado, filtros, tablas y
    gráficas) y el script de abajo los reparte en hojas: las tablas largas
    se parten por filas y repiten su encabezado en la hoja siguiente. Las
    mismas hojas se imprimen (una por página) y se convierten a PDF con
    html2canvas y jsPDF, sin enviar nada al servidor.
--}}
@php
    use App\Filament\Tema;

    $usuario = auth()->user();
    $pie = $encabezado['nombre'].' · '.$reporte['titulo'];
    $fecha = $generado->translatedFormat('d/m/Y \a \l\a\s H:i');
    $nombreArchivo = 'Reporte - '.$reporte['titulo'].' - '.$generado->format('Y-m-d');
    $columnas = max(array_map(fn ($t) => count($t['columnas']), $reporte['tablas']) ?: [0]);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $reporte['titulo'] }} · {{ $encabezado['nombre'] }}</title>
    <script src="{{ Tema::recurso('js/reportes/chart.umd.min.js') }}"></script>
    <script src="{{ Tema::recurso('js/plantillas/html2canvas-pro.min.js') }}"></script>
    <script src="{{ Tema::recurso('js/plantillas/jspdf.umd.min.js') }}"></script>
    <style id="estilo-pagina">@page { size: 215.9mm 279.4mm; margin: 0; }</style>
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { background: #e9e9ec; color: #1b1b1f; font-family: "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif; }

        .barra { position: sticky; top: 0; z-index: 10; display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding: .75rem 1rem; background: #fff; border-bottom: 1px solid #d4d4d8; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
        .barra h1 { margin: 0; font-size: 1rem; flex: 1 1 16rem; min-width: 0; }
        .barra h1 small { display: block; font-weight: 400; color: #555; font-size: .8rem; margin-top: .15rem; }
        .barra label { display: inline-flex; align-items: center; gap: .35rem; font-size: .85rem; color: #333; }
        .barra select { font: inherit; font-size: .85rem; padding: .3rem .4rem; border: 1px solid #c4c4cc; border-radius: .35rem; background: #fff; }
        .barra button { font: inherit; font-size: .875rem; font-weight: 600; padding: .45rem .9rem; border-radius: .4rem; border: 1px solid #b45309; background: #d97706; color: #fff; cursor: pointer; }
        .barra a.boton { font-size: .875rem; font-weight: 600; padding: .45rem .9rem; border-radius: .4rem; border: 1px solid #c4c4cc; background: #fff; color: #1b1b1f; text-decoration: none; }
        .barra button.secundario { background: #fff; color: #1b1b1f; border-color: #c4c4cc; }
        .barra button:disabled { opacity: .5; cursor: progress; }
        .estado { font-size: .8rem; color: #555; min-width: 8rem; }

        #fuente { display: none; }
        #lienzo-graficas { position: fixed; left: -12000px; top: 0; width: 900px; background: #fff; }

        #hojas { display: flex; flex-direction: column; align-items: center; gap: 1.25rem; padding: 1.5rem 1rem 3rem; }
        .hoja { position: relative; display: flex; flex-direction: column; background: #fff; box-shadow: 0 2px 10px rgba(0,0,0,.15); padding: 14mm 14mm 10mm; overflow: hidden; }
        .cuerpo { flex: 1 1 auto; min-height: 0; overflow: hidden; }
        .pie { flex: 0 0 auto; display: flex; justify-content: space-between; gap: 1rem; padding-top: 2.5mm; margin-top: 2mm; border-top: .3mm solid #c9c9cf; font-size: 7.5pt; color: #555; }

        .encabezado { display: flex; align-items: center; gap: 5mm; padding-bottom: 4mm; margin-bottom: 4mm; border-bottom: .6mm solid #1f5f99; }
        .encabezado img { max-height: 24mm; max-width: 40mm; object-fit: contain; }
        .encabezado .colegio { font-size: 16pt; font-weight: 700; line-height: 1.15; }
        .encabezado .texto { margin-top: 1mm; font-size: 9pt; color: #444; line-height: 1.35; }
        .encabezado .titulo { margin-left: auto; text-align: right; }
        .encabezado .titulo strong { display: block; font-size: 12pt; color: #1f5f99; }
        .encabezado .titulo span { font-size: 8pt; color: #555; }
        .mini { display: flex; align-items: center; gap: 3mm; padding-bottom: 2mm; margin-bottom: 3mm; border-bottom: .3mm solid #c9c9cf; font-size: 8.5pt; color: #444; }
        .mini img { max-height: 8mm; max-width: 20mm; object-fit: contain; }
        .mini strong { color: #1b1b1f; }
        .mini span { margin-left: auto; }

        .filtros { display: grid; grid-template-columns: repeat(auto-fill, minmax(55mm, 1fr)); gap: 1.5mm 5mm; margin: 0 0 5mm; padding: 3mm 4mm; background: #f4f6f9; border-radius: 1.5mm; font-size: 8.5pt; }
        .filtros div { line-height: 1.3; }
        .filtros b { display: block; font-size: 7pt; text-transform: uppercase; letter-spacing: .04em; color: #666; font-weight: 600; }

        h2 { margin: 3mm 0 1mm; font-size: 12pt; color: #1f5f99; }
        .descripcion { margin: 0 0 2.5mm; font-size: 7.5pt; color: #555; line-height: 1.35; }
        h3 { margin: 3mm 0 1.5mm; font-size: 9.5pt; }
        .continua { font-weight: 400; color: #777; font-size: 8pt; }
        table { width: 100%; border-collapse: collapse; font-size: 8pt; margin-bottom: 3mm; }
        th, td { padding: 1.1mm 1.6mm; border-bottom: .2mm solid #dcdce0; text-align: left; vertical-align: top; }
        thead th { background: #1f5f99; color: #fff; font-weight: 600; font-size: 7.5pt; vertical-align: bottom; }
        th.num { text-align: right; }
        td.num { text-align: right; white-space: nowrap; }
        tbody td.texto { min-width: 26mm; }
        tbody td.texto:first-child { min-width: 38mm; }
        tbody tr:nth-child(even) td { background: #f7f8fa; }
        tr.subtotal td { background: #eef2f7 !important; font-weight: 600; }
        tr.total td { background: #dde6f0 !important; font-weight: 700; border-top: .4mm solid #1f5f99; }
        .vacio, .aviso { margin: 2mm 0 4mm; padding: 3mm 4mm; font-size: 8.5pt; border-radius: 1.5mm; background: #f4f6f9; color: #444; }
        .aviso { background: #fff4e5; color: #7a4100; }
        .grafica { margin: 1mm 0 5mm; break-inside: avoid; }
        .grafica h4 { margin: 0 0 .5mm; font-size: 9.5pt; }
        .grafica p { margin: 0 0 1.5mm; font-size: 7.5pt; color: #555; }
        .grafica img { display: block; max-width: 100%; max-height: 72mm; margin: 0 auto; object-fit: contain; }
        .grafica img.circular { max-height: 58mm; }

        @media print {
            body { background: #fff; }
            .barra { display: none; }
            #hojas { display: block; padding: 0; }
            .hoja { box-shadow: none; margin: 0; break-after: page; page-break-after: always; }
            .hoja:last-child { break-after: auto; page-break-after: auto; }
        }
    </style>
</head>
<body>
    <div class="barra">
        <h1>
            {{ $reporte['titulo'] }}
            <small>Generado el {{ $fecha }}. Revise las hojas y luego imprima o descargue el PDF.</small>
        </h1>
        <label>Hoja
            <select id="hoja">
                <option value="carta">Carta</option>
                <option value="oficio">Oficio</option>
                <option value="a4">A4</option>
            </select>
        </label>
        <label>Orientación
            <select id="orientacion">
                <option value="vertical">Vertical</option>
                <option value="horizontal" @selected($columnas > 10)>Horizontal</option>
            </select>
        </label>
        <span class="estado" id="estado">Preparando…</span>
        <a class="boton secundario" href="{{ $urlExcel }}">Descargar Excel</a>
        <button type="button" class="secundario" id="imprimir" disabled>Imprimir</button>
        <button type="button" id="pdf" disabled>Descargar PDF</button>
    </div>

    <div id="fuente">
        <div class="encabezado" data-tipo="encabezado">
            @if ($logo)
                <img src="{{ $logo }}" alt="Logo">
            @endif
            <div>
                <div class="colegio">{{ $encabezado['nombre'] }}</div>
                @if (filled($encabezado['texto']))
                    <div class="texto">{!! nl2br(e($encabezado['texto'])) !!}</div>
                @endif
            </div>
            <div class="titulo">
                <strong>{{ $reporte['titulo'] }}</strong>
                <span>{{ $fecha }}</span>
            </div>
        </div>

        <div class="mini" data-tipo="mini">
            @if ($logo)
                <img src="{{ $logo }}" alt="">
            @endif
            <strong>{{ $encabezado['nombre'] }}</strong>
            <span>{{ $reporte['titulo'] }}</span>
        </div>

        <div class="filtros" data-tipo="bloque">
            @foreach ($reporte['filtros'] as [$etiqueta, $valor])
                <div><b>{{ $etiqueta }}</b>{{ $valor }}</div>
            @endforeach
        </div>

        @foreach ($reporte['tablas'] as $tabla)
            <div data-tipo="titulo">
                <h2>{{ $tabla['titulo'] }}</h2>
                <p class="descripcion">{{ $tabla['descripcion'] }}</p>
            </div>

            @if ($tabla['grupos'] === [])
                <p class="vacio" data-tipo="bloque">Sin datos para estos filtros.</p>
            @endif

            @foreach ($tabla['grupos'] as $grupo)
                <div data-tipo="tabla" data-subtitulo="{{ $grupo['titulo'] }}">
                    <table>
                        <thead>
                            <tr>
                                @foreach ($tabla['columnas'] as [$columna, $clase])
                                    <th class="{{ $clase }}">{{ $columna }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($grupo['filas'] as $fila)
                                <tr>
                                    @foreach ($fila as $i => $celda)
                                        <td class="{{ $tabla['columnas'][$i][1] ?? '' }}">{{ $celda }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                            @if ($grupo['total'])
                                <tr class="subtotal">
                                    @foreach ($grupo['total'] as $i => $celda)
                                        <td class="{{ $tabla['columnas'][$i][1] ?? '' }}">{{ $celda }}</td>
                                    @endforeach
                                </tr>
                            @endif
                            @if ($loop->last && $tabla['total'] && (count($tabla['grupos']) > 1 || count($grupo['filas']) > 1))
                                <tr class="total">
                                    @foreach ($tabla['total'] as $i => $celda)
                                        <td class="{{ $tabla['columnas'][$i][1] ?? '' }}">{{ $celda }}</td>
                                    @endforeach
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            @endforeach
        @endforeach

        @if ($reporte['graficas'] !== [] || $reporte['errorGraficas'])
            <div data-tipo="titulo">
                <h2>Gráficas</h2>
                <p class="descripcion">
                    Datos de Neo4j{{ $reporte['sincronizacion'] && $reporte['sincronizacion']['Resultado'] === 'Correcta' ? ', sincronizados el '.\Illuminate\Support\Carbon::parse($reporte['sincronizacion']['Fecha'])->format('d/m/Y \a \l\a\s H:i') : '' }}.
                    Pueden diferir un poco de las tablas: Neo4j cuenta también los días que aún no se han cerrado.
                </p>
            </div>
            @if ($reporte['errorGraficas'])
                <p class="aviso" data-tipo="bloque">No se incluyeron las gráficas porque Neo4j no respondió: {{ $reporte['errorGraficas'] }}</p>
            @endif
            @foreach ($reporte['graficas'] as $i => $grafica)
                <div class="grafica" data-tipo="bloque">
                    <h4>{{ $grafica['titulo'] }}</h4>
                    @if ($grafica['descripcion'])
                        <p>{{ $grafica['descripcion'] }}</p>
                    @endif
                    <img data-grafica="{{ $i }}" alt="{{ $grafica['titulo'] }}">
                </div>
            @endforeach
        @endif
    </div>

    <div id="lienzo-graficas"></div>
    <div id="hojas"></div>

    <script>
        (() => {
            const graficas = @js($reporte['graficas']);
            const pie = @js($pie);
            const pieFecha = @js('Generado el '.$fecha.($usuario ? ' por '.$usuario->name : ''));
            const nombreArchivo = @js($nombreArchivo);
            const TAMANOS = { carta: [215.9, 279.4], oficio: [215.9, 330.2], a4: [210, 297] }

            const fuente = document.getElementById('fuente')
            const hojas = document.getElementById('hojas')
            const estado = document.getElementById('estado')
            const botones = [document.getElementById('imprimir'), document.getElementById('pdf')]
            const elegirHoja = document.getElementById('hoja')
            const elegirOrientacion = document.getElementById('orientacion')

            try {
                const guardado = JSON.parse(localStorage.getItem('reportes.hoja') ?? 'null')
                if (guardado?.hoja in TAMANOS) elegirHoja.value = guardado.hoja
            } catch (e) {}

            const tamano = () => {
                const [ancho, alto] = TAMANOS[elegirHoja.value] ?? TAMANOS.carta
                return elegirOrientacion.value === 'horizontal' ? [alto, ancho] : [ancho, alto]
            }

            // Gráficas: se dibujan una vez fuera de la vista y quedan como imagen.
            const esperas = []

            function dibujarGraficas() {
                const lienzo = document.getElementById('lienzo-graficas')
                graficas.forEach((g, i) => {
                    const img = fuente.querySelector(`img[data-grafica="${i}"]`)
                    if (! img || typeof Chart === 'undefined') return

                    const canvas = document.createElement('canvas')
                    const barras = g.opciones?.indexAxis === 'y' ? (g.datos.labels ?? []).length : 0
                    canvas.width = 900
                    canvas.height = g.tipo === 'doughnut' ? 280 : (barras ? Math.max(160, 70 + barras * 28) : 340)
                    canvas.style.width = canvas.width + 'px'
                    canvas.style.height = canvas.height + 'px'
                    lienzo.appendChild(canvas)

                    const opciones = structuredClone(g.opciones ?? {})
                    for (const eje of Object.values(opciones.scales ?? {})) {
                        if (eje.ticks?.callback === '%') eje.ticks.callback = (v) => v + ' %'
                        eje.grid = { color: '#e4e4e7' }
                        eje.ticks = { color: '#3f3f46', font: { size: 12 }, ...(eje.ticks ?? {}) }
                    }
                    opciones.plugins ??= {}
                    opciones.plugins.legend = { position: 'bottom', labels: { color: '#27272a', font: { size: 12 }, boxWidth: 14 }, ...(opciones.plugins.legend ?? {}) }

                    const datos = structuredClone(g.datos)
                    for (const d of datos.datasets ?? []) {
                        if (g.tipo === 'bar') d.borderRadius = 2
                        if (g.tipo === 'line') { d.borderWidth = 2.5; d.pointRadius = 3 }
                    }

                    const chart = new Chart(canvas, {
                        type: g.tipo,
                        data: datos,
                        options: { ...opciones, responsive: false, animation: false, devicePixelRatio: 2, maintainAspectRatio: false },
                    })
                    img.src = chart.toBase64Image('image/png', 1)
                    // Tamaño reservado: la hoja se reparte antes de que la imagen termine de cargar.
                    if (g.tipo === 'doughnut') img.classList.add('circular')
                    img.width = canvas.width
                    img.height = canvas.height
                    img.style.aspectRatio = `${canvas.width} / ${canvas.height}`
                    esperas.push(img.decode().catch(() => null))
                    chart.destroy()
                    canvas.remove()
                })
            }

            function nuevaHoja(primera) {
                const [ancho, alto] = tamano()
                const hoja = document.createElement('div')
                hoja.className = 'hoja'
                hoja.style.width = ancho + 'mm'
                hoja.style.height = alto + 'mm'

                if (! primera) {
                    hoja.appendChild(fuente.querySelector('[data-tipo="mini"]').cloneNode(true))
                }
                const cuerpo = document.createElement('div')
                cuerpo.className = 'cuerpo'
                hoja.appendChild(cuerpo)

                const pieHoja = document.createElement('div')
                pieHoja.className = 'pie'
                pieHoja.innerHTML = '<span></span><span class="pagina"></span>'
                pieHoja.firstChild.textContent = pie + ' · ' + pieFecha
                hoja.appendChild(pieHoja)

                hojas.appendChild(hoja)
                return cuerpo
            }

            const cabe = (cuerpo) => cuerpo.scrollHeight <= cuerpo.clientHeight + 1

            function paginar() {
                const [ancho, alto] = tamano()
                document.getElementById('estilo-pagina').textContent = `@page { size: ${ancho}mm ${alto}mm; margin: 0; }`
                hojas.innerHTML = ''

                let cuerpo = nuevaHoja(true)
                cuerpo.appendChild(fuente.querySelector('[data-tipo="encabezado"]').cloneNode(true))

                // Un título no se queda solo al pie de una hoja: pasa con lo que sigue.
                const pasarAHojaNueva = () => {
                    const anterior = cuerpo.lastElementChild
                    const tituloSuelto = anterior?.dataset.tipo === 'titulo' && cuerpo.children.length > 1 ? anterior : null
                    tituloSuelto?.remove()
                    cuerpo = nuevaHoja(false)
                    if (tituloSuelto) cuerpo.appendChild(tituloSuelto)
                }

                for (const bloque of fuente.querySelectorAll(':scope > [data-tipo="bloque"], :scope > [data-tipo="titulo"], :scope > [data-tipo="tabla"]')) {
                    if (bloque.dataset.tipo !== 'tabla') {
                        const copia = bloque.cloneNode(true)
                        cuerpo.appendChild(copia)
                        if (! cabe(cuerpo) && cuerpo.children.length > 1) {
                            copia.remove()
                            pasarAHojaNueva()
                            cuerpo.appendChild(copia)
                        }
                        continue
                    }

                    const original = bloque.querySelector('table')
                    const filas = [...original.tBodies[0].rows]
                    const subtitulo = bloque.dataset.subtitulo
                    let parte = 0
                    let tbody = null

                    const empezarParte = () => {
                        const contenedor = document.createElement('div')
                        contenedor.dataset.tipo = 'tabla'
                        if (subtitulo) {
                            const h3 = document.createElement('h3')
                            h3.textContent = subtitulo
                            if (parte > 0) {
                                const continua = document.createElement('span')
                                continua.className = 'continua'
                                continua.textContent = ' (continuación)'
                                h3.appendChild(continua)
                            }
                            contenedor.appendChild(h3)
                        }
                        const tabla = document.createElement('table')
                        tabla.appendChild(original.tHead.cloneNode(true))
                        tbody = document.createElement('tbody')
                        tabla.appendChild(tbody)
                        contenedor.appendChild(tabla)
                        cuerpo.appendChild(contenedor)
                        // Si la tabla es más ancha que la hoja, se achica la letra (hasta 5.5 pt).
                        for (let letra = 8; tabla.scrollWidth > cuerpo.clientWidth + 1 && letra > 5.5; letra -= 0.5) {
                            tabla.style.fontSize = (letra - 0.5) + 'pt'
                            tabla.tHead.querySelectorAll('th').forEach((th) => (th.style.fontSize = (letra - 1) + 'pt'))
                        }
                        parte++
                        return contenedor
                    }

                    let contenedor = empezarParte()
                    for (const fila of filas) {
                        const copia = fila.cloneNode(true)
                        tbody.appendChild(copia)
                        if (cabe(cuerpo)) continue

                        copia.remove()
                        if (tbody.rows.length === 0) {
                            if (cuerpo.children.length === 1) {
                                // No cabe ni en una hoja vacía (fila enorme): se deja cortada.
                                tbody.appendChild(copia)
                                continue
                            }
                            contenedor.remove()
                            parte--
                            pasarAHojaNueva()
                        } else {
                            cuerpo = nuevaHoja(false)
                        }
                        contenedor = empezarParte()
                        tbody.appendChild(copia)
                    }
                }

                const todas = hojas.querySelectorAll('.hoja')
                todas.forEach((hoja, i) => { hoja.querySelector('.pagina').textContent = `Página ${i + 1} de ${todas.length}` })
                estado.textContent = todas.length === 1 ? '1 hoja' : `${todas.length} hojas`
            }

            async function descargarPdf() {
                const [ancho, alto] = tamano()
                const pdf = new jspdf.jsPDF({ unit: 'mm', format: [ancho, alto], orientation: ancho > alto ? 'l' : 'p', compress: true })
                const todas = [...hojas.querySelectorAll('.hoja')]
                for (const [i, hoja] of todas.entries()) {
                    estado.textContent = `Creando el PDF… hoja ${i + 1} de ${todas.length}`
                    const sombra = hoja.style.boxShadow
                    hoja.style.boxShadow = 'none'
                    const lienzo = await html2canvas(hoja, { scale: 2, backgroundColor: '#ffffff', useCORS: true, logging: false })
                    hoja.style.boxShadow = sombra
                    if (i > 0) pdf.addPage([ancho, alto], ancho > alto ? 'l' : 'p')
                    pdf.addImage(lienzo.toDataURL('image/jpeg', 0.92), 'JPEG', 0, 0, ancho, alto)
                }
                const url = URL.createObjectURL(pdf.output('blob'))
                const enlace = document.createElement('a')
                enlace.href = url
                enlace.download = nombreArchivo + '.pdf'
                document.body.appendChild(enlace)
                enlace.click()
                enlace.remove()
                setTimeout(() => URL.revokeObjectURL(url), 5000)
            }

            const ocupado = async (tarea) => {
                botones.forEach((b) => (b.disabled = true))
                try {
                    await tarea()
                } catch (e) {
                    alert('No se pudo completar: ' + (e?.message ?? e))
                    window.opener?.registrarEnBitacora?.('reportes', 'Falló la exportación del reporte', { pila: e?.stack ?? String(e) })
                } finally {
                    botones.forEach((b) => (b.disabled = false))
                    paginar()
                }
            }

            const alCambiar = () => {
                try { localStorage.setItem('reportes.hoja', JSON.stringify({ hoja: elegirHoja.value })) } catch (e) {}
                paginar()
            }
            elegirHoja.addEventListener('change', alCambiar)
            elegirOrientacion.addEventListener('change', alCambiar)
            document.getElementById('imprimir').addEventListener('click', () => window.print())
            document.getElementById('pdf').addEventListener('click', () => ocupado(descargarPdf))

            const iniciar = async () => {
                await document.fonts?.ready
                await Promise.all([...fuente.querySelectorAll('img[src]')].map((img) => img.complete ? null : new Promise((listo) => { img.onload = img.onerror = listo })))
                dibujarGraficas()
                await Promise.all(esperas)
                paginar()
                botones.forEach((b) => (b.disabled = false))
            }
            document.readyState === 'complete' ? iniciar() : window.addEventListener('load', iniciar)
        })()
    </script>
</body>
</html>
