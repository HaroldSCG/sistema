<script>
    document.addEventListener('alpine:init', () => {
        Alpine.data('plantillaIncidencia', (datos) => {
            // Fuera del estado reactivo: Alpine envolvería los nodos del DOM
            // en un Proxy. El editor es un solo <div contenteditable> que se
            // mueve dentro de la hoja cada vez que cambia el diseño.
            let raiz = null
            let editor = null
            let renders = 0
            const miniaturas = new Map()
            const elemento = (nombre) => raiz.querySelector(`[data-pl="${nombre}"]`)

            const FORMATO = { fuente: 'Arial', tamano: 12, interlineado: 1.15, espacio: 8, alineacion: 'justify', sangria: 0 }
            const ORDINALES = ['primera', 'segunda', 'tercera', 'cuarta', 'quinta', 'sexta', 'séptima', 'octava', 'novena', 'décima',
                'undécima', 'duodécima', 'decimotercera', 'decimocuarta', 'decimoquinta', 'decimosexta', 'decimoséptima', 'decimoctava', 'decimonovena', 'vigésima']
            const TEXTO_BASICO = '<p>[Fecha]</p><p>Estudiante: <strong>[Nombre del Estudiante]</strong> — [Sección del Estudiante], jornada [Jornada].</p>'
                + '<p>Falta [Categoría de la falta], [Reincidencia] reincidencia.</p><p>[Motivo]</p>'
            const OPCIONES_DOCX = {
                inWrapper: false, ignoreWidth: false, ignoreHeight: false, ignoreFonts: false, breakPages: true,
                ignoreLastRenderedPageBreak: true, experimental: true, trimXmlDeclaration: true, useBase64URL: true,
                renderHeaders: true, renderFooters: true, renderFootnotes: false, renderEndnotes: false, renderComments: false,
            }

            const leer = (clave, valor) => { try { return JSON.parse(localStorage.getItem('plantillas.' + clave)) ?? valor } catch (e) { return valor } }
            const guardar = (clave, valor) => { try { localStorage.setItem('plantillas.' + clave, JSON.stringify(valor)) } catch (e) {} }
            const normalizar = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim()
            const avisar = (titulo, cuerpo = null, tipo = 'danger') => {
                if (window.FilamentNotification) {
                    const n = new FilamentNotification().title(titulo)
                    if (cuerpo) n.body(cuerpo)
                    n[tipo]?.()
                    n.send()
                } else {
                    alert(cuerpo ? `${titulo}\n${cuerpo}` : titulo)
                }
            }

            // Etiqueta normalizada → clave del campo ("nombre del estudiante" → nombre).
            const indiceCampos = {}
            for (const [clave, etiquetas] of Object.entries(datos.campos)) {
                for (const etiqueta of etiquetas) indiceCampos[normalizar(etiqueta)] ??= clave
            }

            // Mismo orden de claves siempre, para comparar lo actual con lo guardado.
            const normalizarPreferencias = (p) => ({
                formato: Object.fromEntries(Object.keys(FORMATO).map((k) => [k, typeof FORMATO[k] === 'number' ? Number(p.formato?.[k] ?? FORMATO[k]) : (p.formato?.[k] ?? FORMATO[k])])),
                hoja: p.hoja ?? 'diseno',
                firmas: Object.keys(datos.firmas).filter((k) => (p.firmas ?? datos.firmasIniciales).includes(k)),
            })
            // Antes las preferencias se guardaban solas en el navegador; si no hay guardadas en el servidor, se toman de ahí.
            const iniciales = normalizarPreferencias(datos.preferencias ?? { formato: leer('formato', {}) })

            return {
                barra: leer('barra', true),
                modo: 'documento',
                zoom: 1,
                busqueda: '',
                resultados: [],
                buscando: false,
                estudiante: null,
                solicitud: datos.solicitud,
                categorias: datos.categorias,
                categoria: '',
                reincidencia: 1,
                archivos: datos.archivos,
                diseno: leer('diseno', null),
                texto: leer('texto', null),
                motivoActivo: null,
                formato: { ...iniciales.formato },
                hoja: iniciales.hoja,
                hojas: datos.hojas,
                firmas: [...iniciales.firmas],
                firmasDisponibles: datos.firmas,
                guardadas: JSON.stringify(normalizarPreferencias(datos.preferencias ?? {})),
                guardando: false,
                valores: { fecha: datos.fecha },
                pendientes: 0,
                subiendo: null,
                ocupado: false,
                editado: false,
                incluirSuspension: false,
                suspension: { id: null, inicio: '', fin: '', dias: null, regreso: '', motivo: '' },
                suspensionesEstudiante: datos.suspensionesEstudiante ?? [],
                suspensionInicial: datos.suspension,

                async init() {
                    raiz = this.$el
                    editor = document.createElement('div')
                    editor.className = 'pl-editor'
                    editor.lang = 'es'
                    editor.spellcheck = true
                    editor.contentEditable = 'false'
                    editor.addEventListener('input', () => { this.editado = true; this.contarPendientes() })

                    if (this.diseno !== '' && ! this.archivos.disenos.some((d) => d.archivo === this.diseno)) {
                        this.diseno = this.archivos.disenos[0]?.archivo ?? ''
                    }
                    if (! this.archivos.textos.some((t) => t.archivo === this.texto)) {
                        this.texto = this.archivos.textos[0]?.archivo ?? null
                    }

                    this.aplicarFormato()
                    this.cargarTexto()

                    if (this.solicitud) {
                        this.estudiante = this.solicitud.estudiante
                        Object.assign(this.valores, this.solicitud.valores, this.solicitud.estudiante.valores)
                        this.categoria = this.solicitud.severidad ?? ''
                        this.reincidencia = this.sugerida()
                        this.valoresDeFalta()
                        this.llenarCampos()
                        editor.contentEditable = 'true'
                    }

                    // Desde Suspensiones: el estudiante (si no vino una solicitud) y la suspensión ya marcada.
                    if (datos.suspension) {
                        if (! this.estudiante && datos.estudianteSuspension) {
                            this.estudiante = datos.estudianteSuspension
                            Object.assign(this.valores, datos.estudianteSuspension.valores)
                            this.llenarCampos()
                            editor.contentEditable = 'true'
                        }
                        this.cargarSuspension(datos.suspension)
                        this.incluirSuspension = true
                        this.actualizarSuspension(false)
                    }

                    await this.dibujarHoja()
                    this.ajustarZoom()
                },

                // Tamaño de la hoja elegido; "diseno" vuelve al del Word.
                aplicarHoja() {
                    const seccion = elemento('lienzo').querySelector('section')
                    if (! seccion) return
                    seccion.dataset.anchoDiseno ??= seccion.style.width
                    seccion.dataset.altoDiseno ??= seccion.style.minHeight
                    const h = this.hojas[this.hoja]
                    seccion.style.width = h?.ancho ? `${h.ancho / 20}pt` : seccion.dataset.anchoDiseno
                    seccion.style.minHeight = h?.alto ? `${h.alto / 20}pt` : seccion.dataset.altoDiseno
                    this.ajustarZoom()
                },

                // ---------------------------------------------------------
                // Hoja y diseño
                // ---------------------------------------------------------

                async dibujarHoja() {
                    const lienzo = elemento('lienzo')
                    const contenedor = document.createElement('div')
                    let seccion = null

                    if (this.diseno) {
                        try {
                            const respuesta = await fetch(this.urlDiseno(this.diseno), { credentials: 'same-origin' })
                            if (! respuesta.ok) throw new Error(`HTTP ${respuesta.status}`)
                            await docx.renderAsync(await respuesta.blob(), contenedor, null, { ...OPCIONES_DOCX, className: 'pl-d' + (++renders) })
                            seccion = contenedor.querySelector('section')
                        } catch (e) {
                            avisar('No se pudo mostrar el diseño', 'Se usa una hoja en blanco. ' + (e?.message ?? ''))
                            window.registrarEnBitacora?.('plantillas', 'No se pudo dibujar el diseño ' + this.diseno, { pila: e?.stack ?? String(e) })
                            contenedor.replaceChildren()
                        }
                    }

                    if (! seccion) {
                        // Hoja carta con márgenes de 2.54 cm.
                        seccion = document.createElement('section')
                        seccion.style.cssText = 'box-sizing: border-box; width: 612pt; min-height: 792pt; padding: 72pt; display: flex; flex-direction: column;'
                        seccion.appendChild(document.createElement('article'))
                        contenedor.appendChild(seccion)
                    }

                    // Solo la primera hoja: el diseño es de una página.
                    contenedor.querySelectorAll('section').forEach((s) => s !== seccion && s.remove())
                    seccion.classList.add('pl-seccion')
                    const articulo = seccion.querySelector(':scope > article') ?? seccion.appendChild(document.createElement('article'))
                    articulo.replaceChildren(editor)
                    lienzo.replaceChildren(contenedor)
                    this.aplicarHoja()
                },

                urlMarkdown(tipo, archivo) {
                    return datos.urlMarkdown.replace('__tipo__', tipo).replace('__archivo__', encodeURIComponent(archivo))
                },

                urlDiseno(archivo) {
                    const d = this.archivos.disenos.find((x) => x.archivo === archivo)
                    return datos.urlDiseno.replace('__archivo__', encodeURIComponent(archivo)) + (d ? '?v=' + d.version : '')
                },

                async elegirDiseno(archivo) {
                    if (archivo === this.diseno) return
                    this.diseno = archivo
                    guardar('diseno', archivo)
                    await this.dibujarHoja()
                },

                async dibujarMiniaturas() {
                    for (const d of this.archivos.disenos) {
                        const caja = raiz.querySelector(`[data-miniatura="${CSS.escape(d.archivo)}"]`)
                        if (! caja || caja.dataset.version === String(d.version)) continue
                        caja.dataset.version = String(d.version)
                        const clave = d.archivo + '@' + d.version
                        try {
                            if (! miniaturas.has(clave)) {
                                const contenedor = document.createElement('div')
                                const respuesta = await fetch(this.urlDiseno(d.archivo), { credentials: 'same-origin' })
                                await docx.renderAsync(await respuesta.blob(), contenedor, null, { ...OPCIONES_DOCX, className: 'pl-d' + (++renders) })
                                contenedor.querySelectorAll('section').forEach((s, i) => i > 0 && s.remove())
                                miniaturas.set(clave, contenedor)
                            }
                            const contenedor = miniaturas.get(clave)
                            caja.replaceChildren(contenedor)
                            const seccion = contenedor.querySelector('section')
                            const escala = caja.clientWidth / this.tamanoHoja(seccion).ancho
                            contenedor.style.transform = `scale(${escala})`
                        } catch (e) {
                            caja.innerHTML = '<div class="pl-blanca-mini" style="position: static; width: 100%">Sin vista previa</div>'
                        }
                    }
                },

                cambiarZoom(paso) {
                    this.zoom = Math.min(2, Math.max(0.3, Math.round((this.zoom + paso) * 10) / 10))
                },

                ajustarZoom() {
                    this.$nextTick(() => {
                        const marco = elemento('marco')
                        const seccion = elemento('lienzo').querySelector('section')
                        if (! marco || ! seccion) return
                        const disponible = marco.clientWidth - 48
                        this.zoom = Math.min(1, Math.max(0.3, Math.floor((disponible / this.tamanoHoja(seccion).ancho) * 100) / 100))
                    })
                },

                alternarBarra() {
                    this.barra = ! this.barra
                    guardar('barra', this.barra)
                    this.ajustarZoom()
                },

                // ---------------------------------------------------------
                // Texto, espacios y motivo
                // ---------------------------------------------------------

                cargarTexto() {
                    const t = this.archivos.textos.find((x) => x.archivo === this.texto)
                    editor.innerHTML = t?.html || TEXTO_BASICO
                    this.prepararCampos(editor)
                    this.prepararMotivo()
                    this.prepararSuspension()
                    this.prepararFirmas()
                    this.llenarCampos()
                    this.editado = false
                },

                cambiarTexto() {
                    if (this.editado && ! confirm('Se reemplazará el texto del documento, con los cambios que hizo. ¿Continuar?')) {
                        this.texto = leer('texto', this.texto)
                        return
                    }
                    guardar('texto', this.texto)
                    const motivo = this.motivoActivo
                    this.cargarTexto()
                    if (motivo) {
                        const [archivo, i] = motivo.split('#')
                        const a = this.archivos.motivos.find((x) => x.archivo === archivo)
                        if (a?.motivos[i]) this.elegirMotivo(a, Number(i))
                    }
                },

                // Cambia cada "[Etiqueta]" conocida por un <span data-campo>.
                prepararCampos(contenedor) {
                    const recorrido = document.createTreeWalker(contenedor, NodeFilter.SHOW_TEXT, {
                        acceptNode: (n) => n.parentElement?.closest('.pl-campo') ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT,
                    })
                    const nodos = []
                    while (recorrido.nextNode()) nodos.push(recorrido.currentNode)

                    for (const nodo of nodos) {
                        const texto = nodo.nodeValue
                        const patron = /\[([^\[\]\n]{1,60})\]/g
                        let m, ultimo = 0
                        const partes = document.createDocumentFragment()
                        while ((m = patron.exec(texto))) {
                            const clave = indiceCampos[normalizar(m[1])]
                            if (! clave) continue
                            partes.append(texto.slice(ultimo, m.index))
                            const span = document.createElement('span')
                            span.className = 'pl-campo pl-vacio'
                            span.dataset.campo = clave
                            span.dataset.etiqueta = m[0]
                            span.textContent = m[0]
                            partes.append(span)
                            ultimo = m.index + m[0].length
                        }
                        if (ultimo === 0) continue
                        partes.append(texto.slice(ultimo))
                        nodo.replaceWith(partes)
                    }
                },

                // El primer [Motivo] se vuelve el bloque donde va el texto del motivo.
                prepararMotivo() {
                    const marcas = [...editor.querySelectorAll('.pl-campo[data-campo="motivo"]')]
                    const marca = marcas.shift()
                    marcas.forEach((m) => m.replaceWith(m.dataset.etiqueta))
                    if (! marca) return

                    const bloque = this.nuevoBloqueMotivo()
                    const parrafo = marca.closest('p, li, h1, h2, h3, h4, h5, h6, div:not(.pl-editor)')
                    if (parrafo && editor.contains(parrafo) && parrafo.textContent.trim() === marca.textContent.trim()) {
                        parrafo.replaceWith(bloque)
                    } else if (parrafo && editor.contains(parrafo)) {
                        marca.remove()
                        parrafo.after(bloque)
                    } else {
                        marca.replaceWith(bloque)
                    }
                },

                // [Firmas] marca dónde van los espacios para firmar; sin la marca, van al final.
                prepararFirmas() {
                    const marcas = [...editor.querySelectorAll('.pl-campo[data-campo="firmas"]')]
                    const bloque = document.createElement('div')
                    bloque.className = 'pl-firmas'
                    bloque.dataset.bloque = 'firmas'
                    bloque.contentEditable = 'false'
                    const marca = marcas.shift()
                    marcas.forEach((m) => m.remove())
                    const parrafo = marca?.closest('p, li, h1, h2, h3, h4, h5, h6, div:not(.pl-editor)')
                    if (parrafo && editor.contains(parrafo) && parrafo.textContent.trim() === marca.textContent.trim()) {
                        parrafo.replaceWith(bloque)
                    } else if (marca) {
                        marca.remove()
                        ;(parrafo && editor.contains(parrafo) ? parrafo : editor.lastElementChild ?? editor).after(bloque)
                    } else {
                        editor.appendChild(bloque)
                    }
                    this.dibujarFirmas()
                },

                // Dos firmas por fila, con espacio arriba de la línea para firmar.
                dibujarFirmas() {
                    const bloque = editor.querySelector('[data-bloque="firmas"]')
                    if (! bloque) return
                    const marcadas = Object.keys(this.firmasDisponibles).filter((k) => this.firmas.includes(k))
                    if (marcadas.length === 0) {
                        bloque.replaceChildren()
                        return
                    }
                    // Si queda una sola en la última fila, ocupa las dos columnas y queda centrada.
                    const celda = (k, sola) => `<td${sola ? ' colspan="2"' : ''}><p><br></p><p><br></p><p style="text-align: center">______________________________</p>`
                        + `<p style="text-align: center">${this.firmasDisponibles[k]}</p></td>`
                    let html = '<table>'
                    for (let i = 0; i < marcadas.length; i += 2) {
                        const fila = marcadas.slice(i, i + 2)
                        html += '<tr>' + fila.map((k) => celda(k, fila.length === 1 && marcadas.length > 1)).join('') + '</tr>'
                    }
                    bloque.innerHTML = html + '</table>'
                },

                // [Suspensión] marca dónde va el párrafo de la suspensión; sin la marca, va al final (antes de las firmas).
                prepararSuspension() {
                    const marcas = [...editor.querySelectorAll('.pl-campo[data-campo="suspension"]')]
                    const bloque = document.createElement('div')
                    bloque.className = 'pl-suspension'
                    bloque.dataset.bloque = 'suspension'
                    bloque.contentEditable = 'false'
                    const marca = marcas.shift()
                    marcas.forEach((m) => m.remove())
                    const parrafo = marca?.closest('p, li, h1, h2, h3, h4, h5, h6, div:not(.pl-editor)')
                    if (parrafo && editor.contains(parrafo) && parrafo.textContent.trim() === marca.textContent.trim()) {
                        parrafo.replaceWith(bloque)
                    } else if (marca) {
                        marca.remove()
                        ;(parrafo && editor.contains(parrafo) ? parrafo : editor.lastElementChild ?? editor).after(bloque)
                    } else {
                        // Sin [Suspensión] en el texto: justo antes de las firmas, o al final si no hay.
                        const firmas = editor.querySelector('.pl-campo[data-campo="firmas"]')?.closest('p, li, div:not(.pl-editor)')
                        firmas && editor.contains(firmas) ? firmas.before(bloque) : editor.appendChild(bloque)
                    }
                    this.dibujarSuspension()
                },

                // Vacío si no se incluye; si no, el párrafo con sus espacios llenos.
                dibujarSuspension() {
                    const bloque = editor?.querySelector('[data-bloque="suspension"]')
                    if (! bloque) return
                    if (! this.incluirSuspension) {
                        bloque.replaceChildren()
                        this.contarPendientes()
                        return
                    }
                    bloque.innerHTML = '<p>Como medida disciplinaria, se suspende a [Nombre del Estudiante] del [Inicio de la suspensión] al [Fin de la suspensión]'
                        + ' ([Días de suspensión]). Deberá presentarse nuevamente a clases el [Regreso a clases].</p>'
                        + '<p>Motivo de la suspensión: [Motivo de la suspensión]</p>'
                    this.prepararCampos(bloque)
                    this.llenarCampos(null, bloque)
                },

                fechaLarga(iso) {
                    if (! iso) return ''
                    const [a, m, d] = iso.split('-').map(Number)
                    return new Date(a, m - 1, d).toLocaleDateString('es', { day: 'numeric', month: 'long', year: 'numeric' })
                },

                valoresSuspension() {
                    const s = this.incluirSuspension ? this.suspension : {}
                    const dias = Number(s.dias)
                    this.valores.suspension_inicio = this.fechaLarga(s.inicio)
                    this.valores.suspension_fin = this.fechaLarga(s.fin)
                    this.valores.suspension_regreso = this.fechaLarga(s.regreso)
                    this.valores.suspension_dias = dias > 0 ? (dias === 1 ? '1 día lectivo' : `${dias} días lectivos`) : ''
                    this.valores.suspension_motivo = (s.motivo ?? '').trim()
                },

                actualizarSuspension(editado = true) {
                    this.valoresSuspension()
                    this.dibujarSuspension()
                    this.llenarCampos(['suspension_inicio', 'suspension_fin', 'suspension_regreso', 'suspension_dias', 'suspension_motivo'])
                    if (editado) this.editado = true
                },

                alternarSuspension(marcada) {
                    this.incluirSuspension = marcada
                    // Al marcarla sin datos, toma la suspensión más reciente del estudiante.
                    if (marcada && ! this.suspension.inicio && this.suspensionesEstudiante.length > 0) {
                        this.cargarSuspension(this.suspensionesEstudiante[0])
                    }
                    this.actualizarSuspension()
                },

                cargarSuspension(s) {
                    this.suspension = { id: s.id, inicio: s.inicio, fin: s.fin, dias: s.dias, regreso: s.regreso, motivo: s.motivo }
                },

                elegirSuspension(id) {
                    const s = this.suspensionesEstudiante.find((x) => String(x.id) === String(id))
                    if (s) this.cargarSuspension(s)
                    else this.suspension.id = null
                    this.actualizarSuspension()
                },

                // Fechas escritas a mano: la base calcula los días lectivos y el regreso.
                async cambiarFechasSuspension() {
                    this.suspension.id = null
                    const { inicio, fin } = this.suspension
                    if (this.estudiante && inicio && fin && fin >= inicio) {
                        const r = await this.$wire.calcularSuspension(this.estudiante.id, inicio, fin)
                        if (r?.dias !== null && r?.dias !== undefined) this.suspension.dias = r.dias
                        if (r?.regreso) this.suspension.regreso = r.regreso
                    }
                    this.actualizarSuspension()
                },

                alternarFirma(clave, marcada) {
                    this.firmas = marcada ? [...new Set([...this.firmas, clave])] : this.firmas.filter((k) => k !== clave)
                    this.dibujarFirmas()
                },

                nuevoBloqueMotivo() {
                    const bloque = document.createElement('div')
                    bloque.className = 'pl-motivo'
                    bloque.dataset.bloque = 'motivo'
                    bloque.innerHTML = '<p><span class="pl-campo pl-vacio" data-campo="motivo" data-etiqueta="[Motivo]">[Motivo]</span></p>'
                    return bloque
                },

                elegirMotivo(archivo, i) {
                    const motivo = archivo.motivos[i]
                    if (! motivo || ! this.estudiante) return
                    let bloque = editor.querySelector('[data-bloque="motivo"]')
                    if (! bloque) {
                        bloque = this.nuevoBloqueMotivo()
                        editor.appendChild(bloque)
                    }
                    bloque.innerHTML = motivo.html || '<p></p>'
                    this.prepararCampos(bloque)
                    this.motivoActivo = archivo.archivo + '#' + i
                    this.valores.motivo_titulo = motivo.titulo
                    this.llenarCampos(null, bloque)
                    this.llenarCampos(['motivo_titulo'])
                    this.editado = true
                    bloque.scrollIntoView({ behavior: 'smooth', block: 'center' })
                },

                // Pone el valor en los espacios; sin valor, vuelve a la etiqueta resaltada.
                llenarCampos(claves = null, contenedor = editor) {
                    for (const span of contenedor.querySelectorAll('.pl-campo[data-campo]')) {
                        const clave = span.dataset.campo
                        if (clave === 'motivo' || (claves && ! claves.includes(clave))) continue
                        const valor = (this.valores[clave] ?? '').toString()
                        span.textContent = valor !== '' ? valor : span.dataset.etiqueta
                        span.classList.toggle('pl-vacio', valor === '')
                    }
                    this.contarPendientes()
                },

                contarPendientes() {
                    this.pendientes = editor ? editor.querySelectorAll('.pl-campo.pl-vacio').length : 0
                },

                // ---------------------------------------------------------
                // Estudiante, categoría y reincidencia
                // ---------------------------------------------------------

                async buscar() {
                    const texto = this.busqueda.trim()
                    if (texto.length < 2) {
                        this.resultados = []
                        return
                    }
                    this.buscando = true
                    try {
                        const resultados = await this.$wire.buscar(texto)
                        if (texto === this.busqueda.trim()) this.resultados = resultados
                    } finally {
                        this.buscando = false
                    }
                },

                async elegirEstudiante(r) {
                    const datosEstudiante = await this.$wire.estudiante(r.id)
                    if (! datosEstudiante) {
                        avisar('No se encontró al estudiante')
                        return
                    }
                    // Otro estudiante: la solicitud ya no aplica.
                    if (this.solicitud && this.solicitud.estudiante.id !== datosEstudiante.id) {
                        for (const clave of Object.keys(this.solicitud.valores)) this.valores[clave] = ''
                        this.solicitud = null
                    }
                    // Otro estudiante: la suspensión cargada ya no aplica.
                    if (this.estudiante?.id !== datosEstudiante.id) {
                        this.suspension = { id: null, inicio: '', fin: '', dias: null, regreso: '', motivo: '' }
                        this.suspensionInicial = null
                        this.suspensionesEstudiante = await this.$wire.suspensiones(datosEstudiante.id)
                    }
                    this.estudiante = datosEstudiante
                    Object.assign(this.valores, datosEstudiante.valores)
                    this.actualizarSuspension(false)
                    this.busqueda = ''
                    this.resultados = []
                    if (this.categoria) this.reincidencia = this.sugerida()
                    this.valoresDeFalta()
                    this.llenarCampos()
                    editor.contentEditable = 'true'
                },

                elegirCategoria(clave) {
                    this.categoria = clave
                    this.reincidencia = this.sugerida()
                    this.valoresDeFalta()
                    this.llenarCampos(['categoria', 'reincidencia', 'reincidencia_numero'])
                },

                cambiarReincidencia(n) {
                    if (! Number.isFinite(n)) return
                    this.reincidencia = Math.min(20, Math.max(1, n))
                    this.valoresDeFalta()
                    this.llenarCampos(['reincidencia', 'reincidencia_numero'])
                },

                sugerida() {
                    return (this.estudiante?.previas?.[this.categoria] ?? 0) + 1
                },

                valoresDeFalta() {
                    this.valores.categoria = this.categoria ? (this.categorias[this.categoria] ?? '').toLowerCase() : ''
                    this.valores.reincidencia = this.categoria ? this.ordinal(this.reincidencia) : ''
                    this.valores.reincidencia_numero = this.categoria ? String(this.reincidencia) : ''
                },

                ordinal(n) {
                    return ORDINALES[n - 1] ?? `${n}.ª`
                },

                textoPrevias() {
                    const n = this.estudiante?.previas?.[this.categoria] ?? 0
                    const nombre = (this.categorias[this.categoria] ?? '').toLowerCase()
                    return n === 0
                        ? `No tiene faltas ${nombre}s aprobadas antes en el año.`
                        : `Tiene ${n} ${n === 1 ? 'falta ' + nombre + ' aprobada' : 'faltas ' + nombre + 's aprobadas'} antes en el año.`
                },

                motivosTotal() {
                    return this.archivos.motivos.reduce((n, a) => n + a.motivos.length, 0)
                },

                estado() {
                    if (! this.estudiante) return 'Busque al estudiante en la barra lateral para llenar el documento.'
                    const partes = [this.estudiante.valores.nombre]
                    if (! this.categoria) partes.push('falta sin categoría')
                    if (this.pendientes > 0) partes.push(this.pendientes === 1 ? '1 espacio sin llenar' : `${this.pendientes} espacios sin llenar`)
                    return partes.join(' · ')
                },

                // ---------------------------------------------------------
                // Formato
                // ---------------------------------------------------------

                aplicarFormato() {
                    const f = this.formato
                    const serif = ['Cambria', 'Garamond', 'Georgia', 'Times New Roman'].includes(f.fuente)
                    raiz.style.setProperty('--pl-fuente', `'${f.fuente}', ${serif ? 'serif' : 'sans-serif'}`)
                    raiz.style.setProperty('--pl-tamano', `${f.tamano}pt`)
                    raiz.style.setProperty('--pl-interlineado', String(f.interlineado))
                    raiz.style.setProperty('--pl-espacio', `${f.espacio}pt`)
                    raiz.style.setProperty('--pl-alineacion', f.alineacion)
                    raiz.style.setProperty('--pl-sangria', `${f.sangria}cm`)
                },

                restablecerFormato() {
                    this.formato = { ...FORMATO }
                    this.hoja = 'diseno'
                    this.aplicarFormato()
                    this.aplicarHoja()
                },

                preferenciasActuales() {
                    return normalizarPreferencias({ formato: this.formato, hoja: this.hoja, firmas: this.firmas })
                },

                sinGuardar() {
                    return JSON.stringify(this.preferenciasActuales()) !== this.guardadas
                },

                async guardarPreferencias() {
                    this.guardando = true
                    try {
                        const r = await this.$wire.guardarPreferencias(this.preferenciasActuales())
                        if (r?.ok) {
                            this.guardadas = JSON.stringify(normalizarPreferencias(r.preferencias))
                            try { localStorage.removeItem('plantillas.formato') } catch (e) {}
                        }
                    } finally {
                        this.guardando = false
                    }
                },

                comando(nombre) {
                    if (! this.estudiante) return
                    if (! editor.contains(document.getSelection()?.anchorNode)) editor.focus()
                    document.execCommand('styleWithCSS', false, false)
                    document.execCommand(nombre, false, null)
                    this.editado = true
                },

                // ---------------------------------------------------------
                // Archivos de designs/
                // ---------------------------------------------------------

                subir(tipo, evento) {
                    const archivo = evento.target.files?.[0]
                    evento.target.value = ''
                    if (! archivo || this.subiendo) return

                    const extension = archivo.name.split('.').pop().toLowerCase()
                    if (tipo === 'disenos' && extension !== 'docx') return avisar('El diseño debe ser un documento de Word (.docx)')
                    if (tipo !== 'disenos' && ! ['md', 'markdown'].includes(extension)) return avisar('El archivo debe ser Markdown (.md)')

                    this.subiendo = tipo
                    this.$wire.upload('archivo', archivo, async () => {
                        try {
                            const r = await this.$wire.guardarArchivo(tipo)
                            if (r?.ok) {
                                this.archivos = r.archivos
                                if (tipo === 'disenos') await this.elegirDiseno(r.archivo)
                                if (tipo === 'textos') { this.texto = r.archivo; this.cambiarTexto() }
                            }
                        } finally {
                            this.subiendo = null
                            this.$nextTick(() => this.dibujarMiniaturas())
                        }
                    }, () => {
                        this.subiendo = null
                        avisar('No se pudo subir el archivo', 'Revise que no pese más de lo permitido e inténtelo de nuevo.')
                    })
                },

                async eliminar(tipo, archivo, nombre) {
                    const que = { disenos: 'el diseño', textos: 'el texto', motivos: 'los motivos' }[tipo]
                    if (! confirm(`¿Eliminar ${que} "${nombre}"? Se quita de las opciones y de la carpeta designs del sistema.`)) return

                    const r = await this.$wire.eliminarArchivo(tipo, archivo)
                    if (! r?.ok) return
                    this.archivos = r.archivos

                    if (tipo === 'disenos' && this.diseno === archivo) {
                        await this.elegirDiseno(this.archivos.disenos[0]?.archivo ?? '')
                    }
                    if (tipo === 'textos' && this.texto === archivo) {
                        this.texto = this.archivos.textos[0]?.archivo ?? null
                        this.editado = false
                        this.cambiarTexto()
                    }
                    if (tipo === 'motivos' && this.motivoActivo?.startsWith(archivo + '#')) {
                        this.motivoActivo = null
                    }
                    this.$nextTick(() => this.dibujarMiniaturas())
                },

                // ---------------------------------------------------------
                // Salida: imprimir, Word y PDF
                // ---------------------------------------------------------

                nombreArchivo() {
                    const nombre = this.estudiante?.valores?.nombre ?? 'estudiante'
                    return `Incidencia - ${nombre} - ${new Date().toISOString().slice(0, 10)}`
                },

                // Copia de la hoja sin las marcas de pantalla (espacios resaltados, bloque del motivo).
                hojaLimpia() {
                    const contenedor = elemento('lienzo').firstElementChild.cloneNode(true)
                    contenedor.querySelectorAll('.pl-editor').forEach((e) => e.removeAttribute('contenteditable'))
                    contenedor.querySelectorAll('.pl-campo').forEach((s) => s.replaceWith(...s.childNodes))
                    contenedor.querySelectorAll('.pl-motivo').forEach((b) => b.classList.remove('pl-motivo'))
                    return contenedor
                },

                htmlLimpio() {
                    const copia = editor.cloneNode(true)
                    copia.querySelectorAll('.pl-campo').forEach((s) => s.replaceWith(...s.childNodes))
                    copia.querySelectorAll('[data-bloque]').forEach((b) => b.replaceWith(...b.childNodes))
                    return copia.innerHTML
                },

                // Tamaño de la hoja en px según su estilo (docx-preview lo pone en pt), sin importar el zoom.
                tamanoHoja(seccion) {
                    const px = (valor) => {
                        const m = /^([\d.]+)(pt|px|in|cm|mm)?$/.exec((valor ?? '').trim())
                        return m ? parseFloat(m[1]) * ({ pt: 4 / 3, px: 1, in: 96, cm: 96 / 2.54, mm: 96 / 25.4 }[m[2] ?? 'px']) : 0
                    }
                    const ancho = px(seccion?.style.width) || 816
                    const alto = px(seccion?.style.minHeight) || px(seccion?.style.height) || ancho * 11 / 8.5
                    return { ancho, alto }
                },

                imprimir() {
                    const hoja = this.hojaLimpia()
                    const seccion = elemento('lienzo').querySelector('section')
                    const { ancho, alto } = this.tamanoHoja(seccion)
                    const impresion = document.createElement('div')
                    impresion.id = 'pl-impresion'
                    // Las variables del formato viven en #pl-raiz: la copia lleva el mismo id en un envoltorio.
                    const envoltorio = document.createElement('div')
                    envoltorio.id = 'pl-raiz'
                    envoltorio.style.cssText = raiz.style.cssText
                    envoltorio.appendChild(hoja)
                    impresion.appendChild(envoltorio)
                    const pagina = document.createElement('style')
                    pagina.textContent = `@page { size: ${ancho * 0.75}pt ${alto * 0.75}pt; margin: 0; }`
                    impresion.appendChild(pagina)
                    raiz.id = 'pl-raiz-pantalla'
                    document.body.appendChild(impresion)

                    const limpiar = () => {
                        impresion.remove()
                        raiz.id = 'pl-raiz'
                        window.removeEventListener('afterprint', limpiar)
                    }
                    window.addEventListener('afterprint', limpiar)
                    setTimeout(() => { window.print(); setTimeout(limpiar, 1000) }, 50)
                },

                async exportarWord() {
                    this.ocupado = true
                    try {
                        const cuerpo = new FormData()
                        cuerpo.append('html', this.htmlLimpio())
                        cuerpo.append('diseno', this.diseno ?? '')
                        cuerpo.append('formato', JSON.stringify(this.formato))
                        cuerpo.append('hoja', this.hoja)
                        cuerpo.append('nombre', this.nombreArchivo())
                        const respuesta = await fetch(datos.urlWord, {
                            method: 'POST',
                            body: cuerpo,
                            credentials: 'same-origin',
                            headers: { 'X-CSRF-TOKEN': datos.csrf, 'Accept': 'application/octet-stream' },
                        })
                        if (! respuesta.ok) throw new Error(respuesta.status === 419 ? 'La sesión expiró. Recargue la página.' : `El servidor respondió ${respuesta.status}.`)
                        this.descargar(await respuesta.blob(), this.nombreArchivo() + '.docx')
                    } catch (e) {
                        avisar('No se pudo exportar a Word', e?.message ?? null)
                        window.registrarEnBitacora?.('plantillas', 'Falló la exportación a Word', { pila: e?.stack ?? String(e) })
                    } finally {
                        this.ocupado = false
                    }
                },

                async exportarPdf() {
                    this.ocupado = true
                    const fuera = document.createElement('div')
                    try {
                        const seccion = elemento('lienzo').querySelector('section')
                        const { ancho, alto } = this.tamanoHoja(seccion)
                        const envoltorio = document.createElement('div')
                        envoltorio.style.cssText = raiz.style.cssText
                        envoltorio.id = 'pl-raiz'
                        envoltorio.appendChild(this.hojaLimpia())
                        fuera.style.cssText = 'position: fixed; left: -20000px; top: 0; background: #fff;'
                        fuera.appendChild(envoltorio)
                        raiz.id = 'pl-raiz-pantalla'
                        document.body.appendChild(fuera)
                        await document.fonts?.ready

                        const hoja = fuera.querySelector('section')
                        hoja.style.boxShadow = 'none'
                        hoja.style.margin = '0'
                        const lienzo = await html2canvas(hoja, { scale: 2, backgroundColor: '#ffffff', useCORS: true, logging: false })
                        const pdf = new jspdf.jsPDF({ unit: 'pt', format: [ancho * 0.75, alto * 0.75], orientation: ancho > alto ? 'l' : 'p' })
                        // Si el texto pasó de una hoja, la imagen se corta en varias.
                        const altoPagina = Math.round(lienzo.width * (alto / ancho))
                        for (let y = 0, pagina = 0; y < lienzo.height - 2; y += altoPagina, pagina++) {
                            const trozo = document.createElement('canvas')
                            trozo.width = lienzo.width
                            trozo.height = Math.min(altoPagina, lienzo.height - y)
                            const ctx = trozo.getContext('2d')
                            ctx.fillStyle = '#ffffff'
                            ctx.fillRect(0, 0, trozo.width, trozo.height)
                            ctx.drawImage(lienzo, 0, -y)
                            if (pagina > 0) pdf.addPage()
                            pdf.addImage(trozo.toDataURL('image/jpeg', 0.95), 'JPEG', 0, 0, ancho * 0.75, trozo.height * (ancho * 0.75) / lienzo.width)
                        }
                        pdf.save(this.nombreArchivo() + '.pdf')
                    } catch (e) {
                        avisar('No se pudo exportar a PDF', e?.message ?? null)
                        window.registrarEnBitacora?.('plantillas', 'Falló la exportación a PDF', { pila: e?.stack ?? String(e) })
                    } finally {
                        fuera.remove()
                        raiz.id = 'pl-raiz'
                        this.ocupado = false
                    }
                },

                descargar(blob, nombre) {
                    const url = URL.createObjectURL(blob)
                    const enlace = document.createElement('a')
                    enlace.href = url
                    enlace.download = nombre
                    document.body.appendChild(enlace)
                    enlace.click()
                    enlace.remove()
                    setTimeout(() => URL.revokeObjectURL(url), 2000)
                },
            }
        })
    })
</script>
