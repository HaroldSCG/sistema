@php
    $colores = ['exito' => 'success', 'tarde' => 'warning', 'aviso' => 'warning', 'error' => 'danger'];
@endphp

<x-filament-panels::page>
    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('escanerQr', (urlJsQr) => {
                // Fuera del estado reactivo: Alpine envolvería estos objetos
                // nativos en un Proxy y sus métodos dejarían de funcionar.
                // Las secciones de Filament abren su propio x-data, así que
                // los elementos se buscan desde la raíz y no con $refs.
                let raiz = null
                let flujo = null
                let detector = null
                let audio = null
                let ultimoLeido = null
                let ultimoMomento = 0
                const elemento = (nombre) => raiz.querySelector(`[data-escaner="${nombre}"]`)

                return {
                    camara: false,
                    mensajeCamara: null,

                    init() {
                        raiz = this.$el
                        this.$nextTick(() => elemento('entrada').focus())
                    },

                    destroy() {
                        this.apagar()
                    },

                    // El lector USB escribe el código y Enter, como un teclado.
                    enviar() {
                        this.prepararAudio()
                        const entrada = elemento('entrada')
                        const leido = entrada.value.trim()
                        entrada.value = ''
                        entrada.focus()
                        if (leido) this.$wire.registrar(leido)
                    },

                    reenfocar() {
                        setTimeout(() => {
                            if (! document.activeElement || document.activeElement === document.body) elemento('entrada').focus()
                        }, 150)
                    },

                    prepararAudio() {
                        try {
                            audio ??= new (window.AudioContext || window.webkitAudioContext)()
                            if (audio.state === 'suspended') audio.resume()
                        } catch (e) {}
                    },

                    sonar(tipo) {
                        this.prepararAudio()
                        if (! audio) return
                        const tonos = {
                            exito: [[880, 0, .15]],
                            tarde: [[880, 0, .15]],
                            aviso: [[660, 0, .12], [660, .2, .12]],
                            error: [[200, 0, .5]],
                        }[tipo] ?? []
                        const inicio = audio.currentTime
                        for (const [frecuencia, desde, dura] of tonos) {
                            const oscilador = audio.createOscillator()
                            const volumen = audio.createGain()
                            oscilador.type = tipo === 'error' ? 'square' : 'sine'
                            oscilador.frequency.value = frecuencia
                            volumen.gain.setValueAtTime(.3, inicio + desde)
                            volumen.gain.exponentialRampToValueAtTime(.001, inicio + desde + dura)
                            oscilador.connect(volumen).connect(audio.destination)
                            oscilador.start(inicio + desde)
                            oscilador.stop(inicio + desde + dura)
                        }
                    },

                    async alternarCamara() {
                        this.prepararAudio()
                        this.camara ? this.apagar() : await this.encender()
                    },

                    async encender() {
                        this.mensajeCamara = null
                        if (! navigator.mediaDevices?.getUserMedia) {
                            this.mensajeCamara = 'Este navegador no permite usar la cámara aquí. Use el lector USB.'
                            window.registrarEnBitacora?.('camara', this.mensajeCamara)
                            return
                        }
                        try {
                            flujo = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false })
                        } catch (e) {
                            this.mensajeCamara = 'No se pudo abrir la cámara. Revise que el navegador tenga permiso para usarla.'
                            window.registrarEnBitacora?.('camara', this.mensajeCamara, { pila: `${e?.name}: ${e?.message}` })
                            return
                        }
                        try {
                            // BarcodeDetector es nativo en Chrome de Android y macOS; si no está, jsQR.
                            if ('BarcodeDetector' in window && (await BarcodeDetector.getSupportedFormats()).includes('qr_code')) {
                                detector = new BarcodeDetector({ formats: ['qr_code'] })
                            } else {
                                await this.cargarJsQr()
                            }
                        } catch (e) {
                            this.apagar()
                            this.mensajeCamara = 'No se pudo cargar el lector de la cámara. Use el lector USB.'
                            window.registrarEnBitacora?.('camara', this.mensajeCamara, { pila: e?.message ?? null })
                            return
                        }
                        this.camara = true
                        const video = elemento('video')
                        video.srcObject = flujo
                        await video.play()
                        this.leer()
                    },

                    apagar() {
                        this.camara = false
                        flujo?.getTracks().forEach((pista) => pista.stop())
                        flujo = null
                        if (raiz) elemento('entrada').focus()
                    },

                    cargarJsQr() {
                        if (window.jsQR) return Promise.resolve()
                        return new Promise((listo, fallo) => {
                            const script = document.createElement('script')
                            script.src = urlJsQr
                            script.onload = listo
                            script.onerror = fallo
                            document.head.appendChild(script)
                        })
                    },

                    async leer() {
                        if (! this.camara) return
                        const video = elemento('video')
                        let texto = null
                        if (video.readyState >= 2) {
                            if (detector) {
                                texto = (await detector.detect(video).catch(() => []))[0]?.rawValue ?? null
                            } else {
                                const escala = Math.min(1, 640 / video.videoWidth)
                                const lienzo = elemento('lienzo')
                                lienzo.width = Math.round(video.videoWidth * escala)
                                lienzo.height = Math.round(video.videoHeight * escala)
                                const contexto = lienzo.getContext('2d', { willReadFrequently: true })
                                contexto.drawImage(video, 0, 0, lienzo.width, lienzo.height)
                                const imagen = contexto.getImageData(0, 0, lienzo.width, lienzo.height)
                                texto = window.jsQR(imagen.data, imagen.width, imagen.height, { inversionAttempts: 'dontInvert' })?.data ?? null
                            }
                        }
                        // El mismo código frente a la cámara no se vuelve a enviar en 4 segundos.
                        const ahora = Date.now()
                        if (texto && (texto !== ultimoLeido || ahora - ultimoMomento > 4000)) {
                            ultimoLeido = texto
                            ultimoMomento = ahora
                            this.$wire.registrar(texto)
                        }
                        setTimeout(() => this.leer(), 250)
                    },
                }
            })
        })
    </script>

    <div
        x-data="escanerQr(@js(asset('js/jsqr/jsQR.js')))"
        x-on:escaneo.window="sonar($event.detail.tipo)"
        style="display: grid; gap: 1.5rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 24rem), 1fr)); align-items: start;"
    >
        <x-filament::section heading="Lectura" description="Pase el código por el lector, o escríbalo y presione Enter.">
            <div style="display: flex; gap: .75rem; align-items: center;">
                <div style="flex: 1;">
                    <x-filament::input.wrapper>
                        <x-filament::input
                            type="text"
                            data-escaner="entrada"
                            x-on:keydown.enter.prevent="enviar()"
                            x-on:blur="reenfocar()"
                            autocomplete="off"
                            autocapitalize="characters"
                            spellcheck="false"
                            placeholder="Código del estudiante"
                            aria-label="Código del estudiante"
                            style="font-size: 1.5rem; letter-spacing: .05em;"
                        />
                    </x-filament::input.wrapper>
                </div>
                <x-filament::button type="button" x-on:click="enviar()">Registrar</x-filament::button>
            </div>

            <div wire:ignore style="margin-top: 1rem;">
                <x-filament::button type="button" color="gray" icon="heroicon-o-camera" x-on:click="alternarCamara()">
                    <span x-text="camara ? 'Apagar cámara' : 'Usar la cámara'">Usar la cámara</span>
                </x-filament::button>
                <p x-show="mensajeCamara" x-text="mensajeCamara" x-cloak style="margin-top: .75rem; font-size: .875rem; color: var(--danger-600);"></p>
                <video data-escaner="video" x-show="camara" x-cloak muted playsinline style="margin-top: 1rem; width: 100%; max-height: 22rem; border-radius: .75rem; background: #000; object-fit: cover;"></video>
                <canvas data-escaner="lienzo" style="display: none;"></canvas>
            </div>
        </x-filament::section>

        <div>
            @if ($resultado)
                @php $color = $colores[$resultado['tipo']] ?? 'gray'; @endphp
                <div
                    wire:key="resultado-{{ $resultado['hora'] }}-{{ count($recientes) }}"
                    role="status"
                    style="border-radius: .75rem; padding: 2rem 1.5rem; text-align: center; border: 3px solid var(--{{ $color }}-500); background: color-mix(in oklab, var(--{{ $color }}-500) 14%, transparent);"
                >
                    <div style="font-size: 2.75rem; line-height: 1.1; font-weight: 800; color: var(--{{ $color }}-600);">{{ $resultado['titulo'] }}</div>
                    <div style="margin-top: .75rem; font-size: 2rem; line-height: 1.2; font-weight: 700;">{{ $resultado['nombre'] ?? $resultado['codigo'] }}</div>
                    @if ($resultado['nombre'])
                        <div style="margin-top: .25rem; font-size: 1.25rem; opacity: .8;">{{ $resultado['seccion'] ?? 'Sin inscripción vigente' }} · {{ $resultado['codigo'] }}</div>
                    @endif
                    <div style="margin-top: .75rem; font-size: 1.125rem;">{{ $resultado['detalle'] }}</div>
                </div>
            @else
                <div style="border-radius: .75rem; padding: 3rem 1.5rem; text-align: center; border: 2px dashed rgba(127, 127, 127, .35);">
                    <div style="font-size: 1.5rem; font-weight: 600; opacity: .7;">Esperando lectura</div>
                    <div style="margin-top: .5rem; opacity: .6;">El nombre, la sección y el estado aparecen aquí en grande.</div>
                </div>
            @endif
        </div>
    </div>

    @if ($recientes !== [])
        <x-filament::section heading="Últimas lecturas" compact>
            <div style="display: grid; gap: .5rem;">
                @foreach ($recientes as $lectura)
                    <div style="display: flex; flex-wrap: wrap; gap: .25rem 1rem; align-items: center; font-size: .875rem;">
                        <span style="font-variant-numeric: tabular-nums; opacity: .7;">{{ $lectura['hora'] }}</span>
                        <x-filament::badge :color="$colores[$lectura['tipo']] ?? 'gray'">{{ $lectura['titulo'] }}</x-filament::badge>
                        <span style="font-weight: 600;">{{ $lectura['nombre'] ?? $lectura['codigo'] }}</span>
                        <span style="opacity: .7;">{{ $lectura['nombre'] ? ($lectura['seccion'] ?? 'Sin inscripción vigente') : $lectura['detalle'] }}</span>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
