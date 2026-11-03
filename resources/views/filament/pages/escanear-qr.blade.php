@php
    $colores = ['exito' => 'success', 'tarde' => 'warning', 'aviso' => 'warning', 'error' => 'danger'];
@endphp

<x-filament-panels::page>
    <script src="{{ asset('js/lector-camara.js') }}?v={{ filemtime(public_path('js/lector-camara.js')) }}"></script>
    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('escanerQr', (urlJsQr) => {
                // Fuera del estado reactivo: Alpine envolvería estos objetos
                // nativos en un Proxy y sus métodos dejarían de funcionar.
                // Las secciones de Filament abren su propio x-data, así que
                // los elementos se buscan desde la raíz y no con $refs.
                let raiz = null
                let lector = null
                let audio = null
                let avisoLeido = null
                const elemento = (nombre) => raiz.querySelector(`[data-escaner="${nombre}"]`)

                return {
                    camara: false,
                    variasCamaras: false,
                    mensajeCamara: null,
                    ultimoCodigo: null,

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

                    // La lectura con la cámara está en public/js/lector-camara.js.
                    async encender() {
                        this.mensajeCamara = null
                        lector ??= new LectorCamara({
                            video: elemento('video'),
                            lienzo: elemento('lienzo'),
                            urlJsQr,
                            alLeer: (texto) => this.leido(texto),
                        })
                        try {
                            await lector.encender()
                        } catch (e) {
                            this.mensajeCamara = e.message
                            window.registrarEnBitacora?.('camara', e.message, { pila: e.detalle ?? null })
                            return
                        }
                        this.camara = true
                        this.variasCamaras = lector.variasCamaras
                        this.devolverFoco()
                    },

                    async cambiarCamara() {
                        try {
                            await lector.cambiarCamara()
                        } catch (e) {
                            this.camara = false
                            this.mensajeCamara = e.message
                        }
                        this.devolverFoco()
                    },

                    apagar() {
                        this.camara = false
                        lector?.apagar()
                        if (raiz) elemento('entrada').focus()
                    },

                    // En la computadora el foco vuelve al campo para que el lector
                    // USB siga funcionando con la cámara encendida. En el teléfono
                    // no, porque abriría el teclado.
                    devolverFoco() {
                        if (window.matchMedia('(pointer: fine)').matches) elemento('entrada').focus()
                    },

                    leido(texto) {
                        this.ultimoCodigo = texto
                        clearTimeout(avisoLeido)
                        avisoLeido = setTimeout(() => this.ultimoCodigo = null, 1500)
                        this.$wire.registrar(texto)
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
                <div style="display: flex; flex-wrap: wrap; gap: .5rem;">
                    <x-filament::button type="button" color="gray" icon="heroicon-o-camera" x-on:click="alternarCamara()">
                        <span x-text="camara ? 'Apagar cámara' : 'Usar la cámara'">Usar la cámara</span>
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-path" x-show="camara && variasCamaras" x-cloak x-on:click="cambiarCamara()">
                        Cambiar cámara
                    </x-filament::button>
                </div>
                <p x-show="mensajeCamara" x-text="mensajeCamara" x-cloak style="margin-top: .75rem; font-size: .875rem; color: var(--danger-600);"></p>
                <div x-show="camara" x-cloak class="lectura-camara" x-bind:class="{ 'lectura-camara-leido': ultimoCodigo }">
                    <div class="lectura-visor">
                        <video data-escaner="video" muted playsinline class="lectura-video"></video>
                        <div class="lectura-guia" aria-hidden="true"></div>
                    </div>
                    <div class="lectura-estado" role="status" x-text="ultimoCodigo ? `Leído: ${ultimoCodigo}` : 'Buscando código… acerque el carné al recuadro'"></div>
                </div>
                <canvas data-escaner="lienzo" style="display: none;"></canvas>
            </div>
        </x-filament::section>

        <div>
            @if ($resultado)
                @php $color = $colores[$resultado['tipo']] ?? 'gray'; @endphp
                <div
                    wire:key="resultado-{{ $resultado['hora'] }}-{{ count($recientes) }}"
                    role="status"
                    class="lectura-resultado fi-color-{{ $color }}"
                >
                    <div class="lectura-titulo">{{ $resultado['titulo'] }}</div>
                    <div style="margin-top: .75rem; font-size: 2rem; line-height: 1.2; font-weight: 700;">{{ $resultado['nombre'] ?? $resultado['codigo'] }}</div>
                    @if ($resultado['nombre'])
                        <div style="margin-top: .25rem; font-size: 1.25rem; opacity: .8;">{{ $resultado['seccion'] ?? 'Sin inscripción vigente' }} · {{ $resultado['codigo'] }}</div>
                    @endif
                    <div style="margin-top: .75rem; font-size: 1.125rem;">{{ $resultado['detalle'] }}</div>
                </div>
            @else
                <div class="lectura-espera">
                    <div style="font-size: 1.5rem; font-weight: 800;">Esperando lectura</div>
                    <div style="margin-top: .5rem;">El nombre, la sección y el estado aparecen aquí en grande.</div>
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
