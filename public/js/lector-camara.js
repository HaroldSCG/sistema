/*
 * Lector de códigos QR con la cámara, en tiempo real.
 *
 * Todo ocurre en el navegador (teléfono o computadora): se toma cada cuadro
 * del video, se busca un QR y, si aparece, se avisa con alLeer(texto). El
 * servidor solo recibe el texto leído, igual que con el lector USB.
 *
 * Uso:
 *   const lector = new LectorCamara({
 *       video,                   // <video> donde se ve la cámara
 *       lienzo,                  // <canvas> oculto para copiar los cuadros
 *       urlJsQr,                 // ruta de jsQR.js, por si hace falta
 *       alLeer: (texto) => {},   // se llama con cada código leído
 *   })
 *   await lector.encender()      // lanza un Error con un mensaje para mostrar
 *   lector.apagar()
 *
 * Cómo busca el código:
 *  - Si el navegador trae BarcodeDetector (Chrome en Android, macOS y
 *    ChromeOS), lo usa: es nativo y rápido.
 *  - Si no (Chrome y Edge en Windows, Safari en iPhone, Firefox), usa jsQR.
 *    Para que lea códigos pequeños o lejanos, alterna dos pasadas: el cuadro
 *    entero y un recorte del centro, que funciona como un zoom.
 */
(function () {
    // Resolución que se pide a la cámara. Más píxeles = códigos más pequeños legibles.
    const ANCHO_IDEAL = 1280
    const ALTO_IDEAL = 720

    // Ancho máximo del cuadro entero que se pasa a jsQR.
    const ANCHO_MAXIMO = 1280

    // El recorte del centro ocupa esta parte del lado más corto del video.
    const PARTE_CENTRO = 0.6

    // Pausa entre búsquedas, en milisegundos.
    const PAUSA = 120

    // El mismo código frente a la cámara no se vuelve a avisar en este tiempo.
    const ESPERA_REPETIDO = 4000

    class LectorCamara {
        constructor({ video, lienzo, urlJsQr, alLeer }) {
            this.video = video
            this.lienzo = lienzo
            this.urlJsQr = urlJsQr
            this.alLeer = alLeer
            this.flujo = null
            this.detector = null
            this.encendida = false
            this.pasada = 0
            this.ultimoLeido = null
            this.ultimoMomento = 0
            this.camaras = []
            this.indiceCamara = -1
        }

        /** Abre la cámara y empieza a buscar códigos. */
        async encender(idCamara = null) {
            if (! window.isSecureContext) {
                throw new Error('La cámara solo funciona si el sistema se abre con https:// o en http://localhost. Desde un teléfono hace falta https://.')
            }
            if (! navigator.mediaDevices?.getUserMedia) {
                throw new Error('Este navegador no permite usar la cámara. Use el lector USB.')
            }

            const video = idCamara
                ? { deviceId: { exact: idCamara } }
                : { facingMode: { ideal: 'environment' } }
            video.width = { ideal: ANCHO_IDEAL }
            video.height = { ideal: ALTO_IDEAL }

            try {
                this.flujo = await navigator.mediaDevices.getUserMedia({ video, audio: false })
            } catch (e) {
                const error = new Error(e?.name === 'NotAllowedError'
                    ? 'El navegador no tiene permiso para usar la cámara. Actívelo en el candado de la barra de direcciones.'
                    : 'No se pudo abrir la cámara. Revise que no la esté usando otra aplicación.')
                error.detalle = `${e?.name}: ${e?.message}`
                throw error
            }

            // Enfoque automático continuo, si la cámara lo permite (teléfonos).
            const pista = this.flujo.getVideoTracks()[0]
            pista?.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).catch(() => {})

            try {
                await this.prepararDetector()
            } catch (e) {
                this.apagar()
                const error = new Error('No se pudo cargar el lector de la cámara. Use el lector USB.')
                error.detalle = e?.message ?? null
                throw error
            }

            this.video.srcObject = this.flujo
            await this.video.play()
            this.encendida = true
            await this.listarCamaras(pista)
            this.buscar()
        }

        apagar() {
            this.encendida = false
            this.flujo?.getTracks().forEach((pista) => pista.stop())
            this.flujo = null
            this.video.srcObject = null
        }

        /** Pasa a la siguiente cámara (por ejemplo, de la trasera a la frontal). */
        async cambiarCamara() {
            if (this.camaras.length < 2) return
            const siguiente = this.camaras[(this.indiceCamara + 1) % this.camaras.length]
            this.apagar()
            await this.encender(siguiente)
        }

        get variasCamaras() {
            return this.camaras.length > 1
        }

        // Los nombres de las cámaras solo se conocen después de dar el permiso.
        async listarCamaras(pista) {
            try {
                const dispositivos = await navigator.mediaDevices.enumerateDevices()
                this.camaras = dispositivos.filter((d) => d.kind === 'videoinput').map((d) => d.deviceId)
                this.indiceCamara = this.camaras.indexOf(pista?.getSettings().deviceId)
            } catch (e) {
                this.camaras = []
            }
        }

        async prepararDetector() {
            this.detector = null
            if ('BarcodeDetector' in window) {
                const formatos = await BarcodeDetector.getSupportedFormats().catch(() => [])
                if (formatos.includes('qr_code')) {
                    this.detector = new BarcodeDetector({ formats: ['qr_code'] })
                    return
                }
            }
            await this.cargarJsQr()
        }

        cargarJsQr() {
            if (window.jsQR) return Promise.resolve()
            return new Promise((listo, fallo) => {
                const script = document.createElement('script')
                script.src = this.urlJsQr
                script.onload = () => window.jsQR ? listo() : fallo(new Error('jsQR no quedó disponible.'))
                script.onerror = () => fallo(new Error(`No se pudo descargar ${this.urlJsQr}`))
                document.head.appendChild(script)
            })
        }

        /** Ciclo de búsqueda: un cuadro, una búsqueda, una pausa corta, otra vez. */
        async buscar() {
            if (! this.encendida) return
            try {
                const texto = await this.leerCuadro()
                const ahora = Date.now()
                if (texto && (texto !== this.ultimoLeido || ahora - this.ultimoMomento > ESPERA_REPETIDO)) {
                    this.ultimoLeido = texto
                    this.ultimoMomento = ahora
                    this.alLeer(texto)
                }
            } catch (e) {
                // Un cuadro que falla no detiene la búsqueda.
            }
            setTimeout(() => this.buscar(), PAUSA)
        }

        async leerCuadro() {
            const video = this.video
            if (video.readyState < 2 || ! video.videoWidth) return null

            if (this.detector) {
                const codigos = await this.detector.detect(video)
                return codigos[0]?.rawValue || null
            }

            // jsQR: alterna el cuadro entero y el recorte del centro.
            this.pasada = (this.pasada + 1) % 2
            const ancho = video.videoWidth
            const alto = video.videoHeight

            if (this.pasada === 0) {
                const escala = Math.min(1, ANCHO_MAXIMO / ancho)
                return this.jsQr(0, 0, ancho, alto, Math.round(ancho * escala), Math.round(alto * escala), 'dontInvert')
            }

            // El recorte se copia a su tamaño real: los módulos del QR se ven más grandes.
            const lado = Math.round(Math.min(ancho, alto) * PARTE_CENTRO)
            return this.jsQr((ancho - lado) / 2, (alto - lado) / 2, lado, lado, lado, lado, 'attemptBoth')
        }

        // Copia una parte del video al lienzo y la pasa a jsQR.
        jsQr(x, y, ancho, alto, anchoDestino, altoDestino, inversion) {
            const lienzo = this.lienzo
            lienzo.width = anchoDestino
            lienzo.height = altoDestino
            const contexto = lienzo.getContext('2d', { willReadFrequently: true })
            contexto.drawImage(this.video, x, y, ancho, alto, 0, 0, anchoDestino, altoDestino)
            const imagen = contexto.getImageData(0, 0, anchoDestino, altoDestino)
            return window.jsQR(imagen.data, imagen.width, imagen.height, { inversionAttempts: inversion })?.data || null
        }
    }

    window.LectorCamara = LectorCamara
})()
