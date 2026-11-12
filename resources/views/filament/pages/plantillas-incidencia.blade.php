@php
    use App\Filament\Tema;

    $fuentes = App\Services\PlantillasService::FUENTES;
@endphp

<x-filament-panels::page>
    <script src="{{ Tema::recurso('js/plantillas/jszip.min.js') }}"></script>
    <script src="{{ Tema::recurso('js/plantillas/docx-preview.min.js') }}"></script>
    <script src="{{ Tema::recurso('js/plantillas/html2canvas-pro.min.js') }}"></script>
    <script src="{{ Tema::recurso('js/plantillas/jspdf.umd.min.js') }}"></script>
    @include('filament.pages.plantillas-incidencia-script')

    <style>
        .pl-raiz { --pl-barra: 22rem; display: flex; flex-direction: column; gap: .75rem; color: var(--t-tinta); }
        .pl-superior { position: sticky; top: 0; z-index: 20; display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; padding: .5rem .75rem; background: var(--t-superficie); border: 1px solid var(--t-borde); box-shadow: 3px 3px 0 var(--t-sombra); }
        .pl-superior .pl-estado { flex: 1 1 14rem; min-width: 0; font-size: .85rem; color: var(--t-tinta-2); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pl-grupo { display: inline-flex; align-items: center; gap: .25rem; }
        .pl-grupo + .pl-grupo { padding-left: .5rem; border-left: 1px solid var(--t-linea); }
        .pl-icono { display: inline-flex; align-items: center; justify-content: center; min-width: 2rem; height: 2rem; padding: 0 .4rem; border: 1px solid var(--t-borde-campo); background: var(--t-campo); color: var(--t-tinta); font-size: .85rem; cursor: pointer; }
        .pl-icono:hover:not(:disabled) { border-color: var(--t-marca); color: var(--t-marca); }
        .pl-icono:disabled, .pl-boton:disabled { opacity: .45; cursor: not-allowed; }
        .pl-icono svg, .pl-boton svg { width: 1.1rem; height: 1.1rem; }
        .pl-boton { display: inline-flex; align-items: center; gap: .35rem; height: 2rem; padding: 0 .75rem; border: 1px solid var(--t-marca-oscura); background: var(--t-marca); color: var(--t-marca-texto); font-size: .85rem; font-weight: 600; cursor: pointer; box-shadow: 2px 2px 0 var(--t-marca-oscura); }
        .pl-boton:hover:not(:disabled) { background: var(--t-marca-hover); }
        .pl-boton.pl-secundario { background: var(--t-campo); color: var(--t-tinta); border-color: var(--t-borde-campo); box-shadow: 2px 2px 0 var(--t-sombra); }
        .pl-boton.pl-secundario:hover:not(:disabled) { border-color: var(--t-marca); color: var(--t-marca); background: var(--t-campo); }
        .pl-boton.pl-ancho { width: 100%; justify-content: center; }

        .pl-cuerpo { display: flex; gap: .75rem; align-items: flex-start; }
        .pl-lateral { flex: 0 0 var(--pl-barra); width: var(--pl-barra); position: sticky; top: 3.75rem; max-height: calc(100vh - 5rem); overflow-y: auto; background: var(--t-superficie); border: 1px solid var(--t-borde); box-shadow: 3px 3px 0 var(--t-sombra); }
        .pl-seccion-lat { padding: .85rem 1rem; border-bottom: 1px solid var(--t-linea); }
        .pl-seccion-lat:last-child { border-bottom: 0; }
        .pl-seccion-lat h3 { display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin: 0 0 .5rem; font-size: .78rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--t-tinta-2); }
        .pl-ayuda { margin: .35rem 0 0; font-size: .78rem; color: var(--t-tinta-3); line-height: 1.35; }
        .pl-ayuda code { font-size: .74rem; background: var(--t-superficie-2); padding: 0 .2rem; }
        .pl-campo-form { width: 100%; height: 2.1rem; padding: 0 .5rem; border: 1px solid var(--t-borde-campo); background: var(--t-campo); color: var(--t-tinta); font-size: .875rem; }
        .pl-campo-form:focus { outline: 2px solid var(--t-foco); border-color: var(--t-marca); }
        .pl-etiqueta { display: block; margin: .55rem 0 .2rem; font-size: .8rem; color: var(--t-tinta-2); }
        .pl-fila { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; }

        .pl-resultados { margin-top: .35rem; border: 1px solid var(--t-borde); max-height: 16rem; overflow-y: auto; }
        .pl-resultado { display: block; width: 100%; text-align: left; padding: .45rem .6rem; border-bottom: 1px solid var(--t-linea); background: var(--t-campo); cursor: pointer; }
        .pl-resultado:last-child { border-bottom: 0; }
        .pl-resultado:hover, .pl-resultado:focus { background: var(--t-marca-suave); outline: none; }
        .pl-resultado strong { display: block; font-size: .875rem; }
        .pl-resultado span { display: block; font-size: .75rem; color: var(--t-tinta-3); }
        .pl-tarjeta { padding: .6rem .7rem; border: 1px solid var(--t-marca); background: var(--t-marca-suave); }
        .pl-tarjeta strong { display: block; }
        .pl-tarjeta span { display: block; font-size: .8rem; color: var(--t-tinta-2); }
        .pl-aviso { padding: .5rem .65rem; margin-bottom: .6rem; border-left: 3px solid var(--t-acento); background: var(--t-acento-suave); font-size: .8rem; }

        .pl-opciones { display: flex; flex-direction: column; gap: .3rem; }
        .pl-opcion { display: flex; align-items: center; gap: .5rem; width: 100%; text-align: left; padding: .4rem .6rem; border: 1px solid var(--t-borde-campo); background: var(--t-campo); font-size: .85rem; cursor: pointer; }
        .pl-opcion:hover:not(:disabled) { border-color: var(--t-marca); }
        .pl-opcion.pl-activa { border-color: var(--t-marca); background: var(--t-marca-suave); font-weight: 600; box-shadow: inset 3px 0 0 var(--t-marca); }
        .pl-opcion:disabled { opacity: .5; cursor: not-allowed; }
        .pl-grupo-motivos { margin: .5rem 0 .25rem; font-size: .72rem; color: var(--t-tinta-3); text-transform: uppercase; letter-spacing: .04em; }
        .pl-segmentos { display: grid; grid-template-columns: repeat(3, 1fr); }
        .pl-segmentos button { height: 2.1rem; border: 1px solid var(--t-borde-campo); margin-left: -1px; background: var(--t-campo); font-size: .85rem; cursor: pointer; }
        .pl-segmentos button:first-child { margin-left: 0; }
        .pl-segmentos button.pl-activa { position: relative; z-index: 1; border-color: var(--t-marca-oscura); background: var(--t-marca); color: var(--t-marca-texto); font-weight: 600; }
        .pl-segmentos button:disabled { opacity: .5; cursor: not-allowed; }
        .pl-checks { display: flex; flex-direction: column; gap: .35rem; }
        .pl-check { display: flex; align-items: center; gap: .5rem; font-size: .85rem; cursor: pointer; }
        .pl-check input { width: 1rem; height: 1rem; accent-color: var(--t-marca); }
        .pl-contador { display: flex; align-items: center; gap: .4rem; }
        .pl-contador input { width: 3.5rem; text-align: center; }
        .pl-contador .pl-ordinal { font-weight: 600; }

        .pl-archivos { display: flex; flex-direction: column; gap: .3rem; }
        .pl-archivo { display: flex; align-items: center; gap: .4rem; padding: .35rem .5rem; border: 1px solid var(--t-borde); background: var(--t-campo); font-size: .82rem; }
        .pl-archivo > span { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pl-archivo small { color: var(--t-tinta-3); }
        .pl-quitar { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 1.5rem; height: 1.5rem; border: 1px solid transparent; color: var(--t-tinta-3); background: transparent; cursor: pointer; font-size: 1rem; line-height: 1; }
        .pl-quitar:hover { color: #c0392b; border-color: currentColor; }
        .pl-bajar { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 1.5rem; height: 1.5rem; border: 1px solid transparent; color: var(--t-tinta-3); }
        .pl-bajar:hover { color: var(--t-marca); border-color: currentColor; }
        .pl-bajar svg { width: 1rem; height: 1rem; }
        .pl-fijo { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 1.5rem; height: 1.5rem; color: var(--t-tinta-3); }
        .pl-fijo svg { width: .95rem; height: .95rem; }
        .pl-disenos { display: grid; grid-template-columns: repeat(2, 1fr); gap: .5rem; }
        .pl-diseno { position: relative; display: flex; flex-direction: column; border: 1px solid var(--t-borde-campo); background: var(--t-campo); cursor: pointer; text-align: left; }
        .pl-diseno.pl-activa { border-color: var(--t-marca); box-shadow: 0 0 0 2px var(--t-marca); }
        .pl-diseno .pl-quitar { position: absolute; top: .2rem; right: .2rem; z-index: 2; background: var(--t-superficie); border-color: var(--t-borde); }
        .pl-miniatura { position: relative; height: 8.4rem; overflow: hidden; background: #fff; border-bottom: 1px solid var(--t-borde); }
        .pl-miniatura > div { position: absolute; top: 0; left: 0; transform-origin: 0 0; pointer-events: none; }
        .pl-miniatura .pl-blanca-mini { display: flex; height: 100%; align-items: center; justify-content: center; color: #999; font-size: .75rem; }
        .pl-diseno > span { padding: .3rem .4rem; font-size: .75rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pl-subir { position: relative; overflow: hidden; }
        .pl-subir input { position: absolute; inset: 0; opacity: 0; cursor: pointer; }

        .pl-marco { flex: 1; min-width: 0; overflow: auto; padding: 1.5rem; background: var(--t-trama); border: 1px solid var(--t-borde); min-height: calc(100vh - 9rem); }
        .pl-lienzo { width: max-content; margin: 0 auto; }
        .pl-lienzo section.pl-seccion { background: #fff; color: #000; box-shadow: 0 2px 12px rgba(0, 0, 0, .25); margin: 0 auto; }
        .pl-cargando { padding: 4rem 1rem; text-align: center; color: var(--t-tinta-3); }

        #pl-raiz .pl-editor { outline: none; min-height: 4rem; font-family: var(--pl-fuente); font-size: var(--pl-tamano); line-height: var(--pl-interlineado); text-align: var(--pl-alineacion); color: #000; }
        #pl-raiz .pl-editor[contenteditable="false"] { cursor: default; }
        /* docx-preview pone la fuente del Word a p y span; el formato del editor manda (salvo un estilo puesto a mano). */
        #pl-raiz .pl-editor :where(p, li, td, th, div, span, strong, b, em, i, u, s, blockquote, h1, h2, h3, h4, h5, h6) { font-family: inherit; color: inherit; letter-spacing: normal; }
        #pl-raiz .pl-editor :where(p, li, td, th, div, span, blockquote) { font-size: inherit; }
        #pl-raiz .pl-editor p, #pl-raiz .pl-editor li, #pl-raiz .pl-editor div:not(.pl-motivo) { margin: 0 0 var(--pl-espacio); line-height: var(--pl-interlineado); }
        #pl-raiz .pl-editor p { text-indent: var(--pl-sangria); }
        #pl-raiz .pl-editor h1, #pl-raiz .pl-editor h2, #pl-raiz .pl-editor h3 { margin: 0 0 var(--pl-espacio); font-weight: 700; line-height: 1.2; text-indent: 0; }
        #pl-raiz .pl-editor h1 { font-size: 1.6em; } #pl-raiz .pl-editor h2 { font-size: 1.35em; } #pl-raiz .pl-editor h3 { font-size: 1.15em; }
        #pl-raiz .pl-editor ul, #pl-raiz .pl-editor ol { margin: 0 0 var(--pl-espacio); padding-left: 1.25cm; }
        #pl-raiz .pl-editor ul { list-style: disc; } #pl-raiz .pl-editor ol { list-style: decimal; }
        #pl-raiz .pl-editor table { width: 100%; border-collapse: collapse; margin: 0 0 var(--pl-espacio); }
        #pl-raiz .pl-editor th, #pl-raiz .pl-editor td { padding: .1cm .2cm; vertical-align: top; text-indent: 0; }
        #pl-raiz .pl-editor th { font-weight: 400; }
        #pl-raiz .pl-editor blockquote { margin: 0 0 var(--pl-espacio) 1.25cm; }
        #pl-raiz .pl-editor hr { border: 0; border-top: 1px solid #000; margin: .2cm 0; }
        #pl-raiz .pl-editor .pl-campo { background: rgba(79, 112, 92, .12); border-bottom: 1px dotted #4f705c; }
        #pl-raiz .pl-editor .pl-campo.pl-vacio { background: #fff3b0; border-bottom-color: #c4780b; color: #6b4a00; }
        #pl-raiz .pl-editor .pl-firmas { margin: 0; }
        #pl-raiz .pl-editor .pl-firmas table { margin: 0; }
        #pl-raiz .pl-editor .pl-firmas td p { margin: 0; text-indent: 0; text-align: center; }
        #pl-raiz .pl-editor .pl-motivo { margin: 0; outline: 1px dashed rgba(79, 112, 92, .45); outline-offset: 2px; }
        #pl-raiz .pl-editor .pl-suspension { margin: 0; outline: 1px dashed rgba(180, 83, 9, .45); outline-offset: 2px; }
        #pl-raiz .pl-editor .pl-suspension:empty { display: none; }
        .pl-suspension-campos { display: grid; grid-template-columns: 1fr 1fr; gap: .4rem .5rem; margin-top: .5rem; }
        .pl-suspension-campos .pl-ancho2 { grid-column: 1 / -1; }
        .pl-suspension-campos textarea.pl-campo-form { height: auto; min-height: 4rem; padding: .35rem .5rem; resize: vertical; }

        .pl-raiz.pl-sin-barra .pl-lateral { display: none; }
        @media (max-width: 64rem) {
            .pl-cuerpo { flex-direction: column; }
            .pl-lateral { position: static; width: 100%; flex-basis: auto; max-height: none; }
            .pl-marco { width: 100%; }
        }

        #pl-impresion { display: none; }
        @media print {
            body > *:not(#pl-impresion) { display: none !important; }
            body { background: #fff !important; }
            body::before, body::after { display: none !important; }
            #pl-impresion { display: block !important; }
            #pl-impresion section.pl-seccion { box-shadow: none !important; margin: 0 !important; break-after: page; }
        }
    </style>

    <div id="pl-raiz" wire:ignore x-data="plantillaIncidencia(@js($this->datosIniciales()))" class="pl-raiz" :class="{ 'pl-sin-barra': ! barra }">
        {{-- Barra superior: barra lateral, formato rápido, zoom y salida --}}
        <div class="pl-superior">
            <div class="pl-grupo">
                <button type="button" class="pl-icono" x-on:click="alternarBarra()" :title="barra ? 'Ocultar la barra lateral' : 'Mostrar la barra lateral'" :aria-pressed="barra">
                    <x-filament::icon icon="heroicon-o-bars-3-bottom-left" />
                </button>
            </div>
            <div class="pl-grupo" aria-label="Formato del texto seleccionado">
                <button type="button" class="pl-icono" x-on:mousedown.prevent="comando('bold')" :disabled="! estudiante" title="Negrita (Ctrl+B)"><strong>N</strong></button>
                <button type="button" class="pl-icono" x-on:mousedown.prevent="comando('italic')" :disabled="! estudiante" title="Cursiva (Ctrl+I)"><em>K</em></button>
                <button type="button" class="pl-icono" x-on:mousedown.prevent="comando('underline')" :disabled="! estudiante" title="Subrayado (Ctrl+U)"><u>S</u></button>
                <button type="button" class="pl-icono" x-on:mousedown.prevent="comando('justifyLeft')" :disabled="! estudiante" title="Alinear a la izquierda"><x-filament::icon icon="heroicon-o-bars-3-bottom-left" /></button>
                <button type="button" class="pl-icono" x-on:mousedown.prevent="comando('justifyCenter')" :disabled="! estudiante" title="Centrar"><x-filament::icon icon="heroicon-o-bars-3" /></button>
                <button type="button" class="pl-icono" x-on:mousedown.prevent="comando('justifyRight')" :disabled="! estudiante" title="Alinear a la derecha"><x-filament::icon icon="heroicon-o-bars-3-bottom-right" /></button>
                <button type="button" class="pl-icono" x-on:mousedown.prevent="comando('justifyFull')" :disabled="! estudiante" title="Justificar"><x-filament::icon icon="heroicon-o-bars-4" /></button>
            </div>
            <div class="pl-grupo" aria-label="Zoom">
                <button type="button" class="pl-icono" x-on:click="cambiarZoom(-0.1)" title="Alejar">−</button>
                <button type="button" class="pl-icono" x-on:click="ajustarZoom()" title="Ajustar al ancho" x-text="Math.round(zoom * 100) + '%'"></button>
                <button type="button" class="pl-icono" x-on:click="cambiarZoom(0.1)" title="Acercar">+</button>
            </div>
            <div class="pl-estado" x-text="estado()"></div>
            <div class="pl-grupo">
                <button type="button" class="pl-boton pl-secundario" x-on:click="imprimir()" :disabled="! estudiante || ocupado">
                    <x-filament::icon icon="heroicon-o-printer" /> Imprimir
                </button>
                <button type="button" class="pl-boton pl-secundario" x-on:click="exportarWord()" :disabled="! estudiante || ocupado">
                    <x-filament::icon icon="heroicon-o-document-arrow-down" /> Word
                </button>
                <button type="button" class="pl-boton" x-on:click="exportarPdf()" :disabled="! estudiante || ocupado">
                    <x-filament::icon icon="heroicon-o-arrow-down-tray" /> PDF
                </button>
            </div>
        </div>

        <div class="pl-cuerpo">
            {{-- Barra lateral --}}
            <aside class="pl-lateral" aria-label="Opciones del documento">
                {{-- Datos del documento --}}
                <div x-show="modo === 'documento'">
                    <div class="pl-seccion-lat">
                        <h3>Estudiante</h3>
                        <template x-if="solicitud">
                            <div class="pl-aviso">
                                Datos cargados de la solicitud aprobada del <span x-text="solicitud.valores.fecha_incidencia"></span>:
                                <strong x-text="solicitud.valores.incidencia"></strong>.
                            </div>
                        </template>
                        <template x-if="suspensionInicial">
                            <div class="pl-aviso">Incluye la suspensión registrada en el módulo Suspensiones.</div>
                        </template>
                        <template x-if="estudiante">
                            <div class="pl-tarjeta">
                                <strong x-text="estudiante.valores.nombre"></strong>
                                <span x-text="estudiante.valores.codigo + (estudiante.valores.seccion ? ' · ' + estudiante.valores.seccion : '')"></span>
                                <span x-show="estudiante.valores.jornada" x-text="'Jornada ' + estudiante.valores.jornada"></span>
                            </div>
                        </template>
                        <label class="pl-etiqueta" for="pl-busqueda" x-text="estudiante ? 'Cambiar de estudiante' : 'Buscar por nombre o código'"></label>
                        <input id="pl-busqueda" type="search" class="pl-campo-form" placeholder="Escriba al menos 2 letras" autocomplete="off"
                            x-model="busqueda" x-on:input.debounce.300ms="buscar()" x-on:keydown.down.prevent="$el.parentElement.querySelector('.pl-resultado')?.focus()">
                        <div class="pl-ayuda" x-show="buscando">Buscando…</div>
                        <div class="pl-ayuda" x-show="! buscando && busqueda.trim().length >= 2 && resultados.length === 0">No se encontró ningún estudiante.</div>
                        <div class="pl-resultados" x-show="resultados.length > 0">
                            <template x-for="r in resultados" :key="r.id">
                                <button type="button" class="pl-resultado" x-on:click="elegirEstudiante(r)"
                                    x-on:keydown.down.prevent="$el.nextElementSibling?.focus()" x-on:keydown.up.prevent="$el.previousElementSibling?.focus()">
                                    <strong x-text="r.nombre + (r.activo ? '' : ' (inactivo)')"></strong>
                                    <span x-text="r.codigo + (r.seccion ? ' · ' + r.seccion : '') + (r.jornada ? ' · ' + r.jornada : '')"></span>
                                </button>
                            </template>
                        </div>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>Motivo</h3>
                        <p class="pl-ayuda" x-show="! estudiante" style="margin: 0 0 .4rem">Elija primero al estudiante.</p>
                        <p class="pl-ayuda" x-show="motivosTotal() === 0" style="margin: 0">No hay motivos cargados. Cárguelos en Editar formato.</p>
                        <template x-for="archivo in archivos.motivos" :key="archivo.archivo">
                            <div>
                                <div class="pl-grupo-motivos" x-show="archivos.motivos.length > 1" x-text="archivo.nombre"></div>
                                <div class="pl-opciones">
                                    <template x-for="(m, i) in archivo.motivos" :key="archivo.archivo + i">
                                        <button type="button" class="pl-opcion" :class="{ 'pl-activa': motivoActivo === archivo.archivo + '#' + i }"
                                            :disabled="! estudiante" x-on:click="elegirMotivo(archivo, i)" x-text="m.titulo"></button>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>Categoría de la falta</h3>
                        <div class="pl-segmentos" role="radiogroup" aria-label="Categoría de la falta">
                            <template x-for="(nombre, clave) in categorias" :key="clave">
                                <button type="button" role="radio" :aria-checked="categoria === clave" :class="{ 'pl-activa': categoria === clave }"
                                    :disabled="! estudiante" x-on:click="elegirCategoria(clave)" x-text="nombre"></button>
                            </template>
                        </div>
                        <label class="pl-etiqueta" for="pl-reincidencia">Reincidencia</label>
                        <div class="pl-contador">
                            <button type="button" class="pl-icono" :disabled="! estudiante || reincidencia <= 1" x-on:click="cambiarReincidencia(reincidencia - 1)" title="Menos">−</button>
                            <input id="pl-reincidencia" type="number" min="1" max="20" class="pl-campo-form" :disabled="! estudiante"
                                :value="reincidencia" x-on:change="cambiarReincidencia(parseInt($event.target.value, 10))">
                            <button type="button" class="pl-icono" :disabled="! estudiante || reincidencia >= 20" x-on:click="cambiarReincidencia(reincidencia + 1)" title="Más">+</button>
                            <span class="pl-ordinal" x-text="ordinal(reincidencia)"></span>
                        </div>
                        <p class="pl-ayuda" x-show="estudiante && categoria" x-text="textoPrevias()"></p>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>Suspensión</h3>
                        <label class="pl-check">
                            <input type="checkbox" :checked="incluirSuspension" :disabled="! estudiante" x-on:change="alternarSuspension($event.target.checked)">
                            <span>Incluir información de la suspensión</span>
                        </label>
                        <div x-show="incluirSuspension" x-cloak>
                            <template x-if="suspensionesEstudiante.length > 0">
                                <div style="margin-top: .5rem">
                                    <label class="pl-etiqueta" for="pl-suspension-elegida">Suspensión registrada</label>
                                    <select id="pl-suspension-elegida" class="pl-campo-form" x-on:change="elegirSuspension($event.target.value)">
                                        <option value="">Escribir los datos a mano</option>
                                        <template x-for="s in suspensionesEstudiante" :key="s.id">
                                            <option :value="s.id" :selected="suspension.id === s.id" x-text="s.texto"></option>
                                        </template>
                                    </select>
                                </div>
                            </template>
                            <div class="pl-suspension-campos">
                                <div>
                                    <label class="pl-etiqueta" for="pl-sus-inicio">Desde</label>
                                    <input id="pl-sus-inicio" type="date" class="pl-campo-form" x-model="suspension.inicio" x-on:change="cambiarFechasSuspension()">
                                </div>
                                <div>
                                    <label class="pl-etiqueta" for="pl-sus-fin">Hasta</label>
                                    <input id="pl-sus-fin" type="date" class="pl-campo-form" x-model="suspension.fin" x-on:change="cambiarFechasSuspension()">
                                </div>
                                <div>
                                    <label class="pl-etiqueta" for="pl-sus-dias">Días lectivos</label>
                                    <input id="pl-sus-dias" type="number" min="1" max="60" class="pl-campo-form" x-model.number="suspension.dias" x-on:change="actualizarSuspension()">
                                </div>
                                <div>
                                    <label class="pl-etiqueta" for="pl-sus-regreso">Regresa el</label>
                                    <input id="pl-sus-regreso" type="date" class="pl-campo-form" x-model="suspension.regreso" x-on:change="actualizarSuspension()">
                                </div>
                                <div class="pl-ancho2">
                                    <label class="pl-etiqueta" for="pl-sus-motivo">Motivo de la suspensión</label>
                                    <textarea id="pl-sus-motivo" class="pl-campo-form" maxlength="500" x-model="suspension.motivo" x-on:input.debounce.300ms="actualizarSuspension()"></textarea>
                                </div>
                            </div>
                            <p class="pl-ayuda">Se agrega al documento antes de las firmas, o donde el texto tenga [Suspensión].</p>
                        </div>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>Firmas</h3>
                        <div class="pl-checks">
                            <template x-for="(nombre, clave) in firmasDisponibles" :key="clave">
                                <label class="pl-check">
                                    <input type="checkbox" :value="clave" :checked="firmas.includes(clave)" x-on:change="alternarFirma(clave, $event.target.checked)">
                                    <span x-text="nombre"></span>
                                </label>
                            </template>
                        </div>
                        <p class="pl-ayuda">Solo las marcadas tienen espacio para firmar en el documento.</p>
                    </div>

                    <div class="pl-seccion-lat" x-show="archivos.textos.length > 1">
                        <h3>Texto predeterminado</h3>
                        <select class="pl-campo-form" x-model="texto" x-on:change="cambiarTexto()">
                            <template x-for="t in archivos.textos" :key="t.archivo">
                                <option :value="t.archivo" x-text="t.nombre" :selected="t.archivo === texto"></option>
                            </template>
                        </select>
                    </div>

                    <div class="pl-seccion-lat">
                        <button type="button" class="pl-boton pl-secundario pl-ancho" x-on:click="modo = 'formato'; $nextTick(() => dibujarMiniaturas())">
                            <x-filament::icon icon="heroicon-o-paint-brush" /> Editar formato
                        </button>
                    </div>
                </div>

                {{-- Formato y archivos --}}
                <div x-show="modo === 'formato'" x-cloak>
                    <div class="pl-seccion-lat">
                        <button type="button" class="pl-boton pl-secundario pl-ancho" x-on:click="modo = 'documento'">
                            <x-filament::icon icon="heroicon-o-arrow-left" /> Volver a los datos
                        </button>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>Letra</h3>
                        <label class="pl-etiqueta" for="pl-fuente">Fuente</label>
                        <select id="pl-fuente" class="pl-campo-form" x-model="formato.fuente" x-on:change="aplicarFormato()" :style="`font-family: '${formato.fuente}'`">
                            @foreach ($fuentes as $fuente)
                                <option value="{{ $fuente }}" style="font-family: '{{ $fuente }}'">{{ $fuente }}</option>
                            @endforeach
                        </select>
                        <div class="pl-fila">
                            <div>
                                <label class="pl-etiqueta" for="pl-tamano">Tamaño</label>
                                <select id="pl-tamano" class="pl-campo-form" x-model.number="formato.tamano" x-on:change="aplicarFormato()">
                                    @foreach ([9, 10, 10.5, 11, 12, 13, 14, 16] as $tamano)
                                        <option value="{{ $tamano }}">{{ $tamano }} pt</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="pl-etiqueta" for="pl-alineacion">Alineación</label>
                                <select id="pl-alineacion" class="pl-campo-form" x-model="formato.alineacion" x-on:change="aplicarFormato()">
                                    <option value="justify">Justificada</option>
                                    <option value="left">Izquierda</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>Espaciado</h3>
                        <div class="pl-fila">
                            <div>
                                <label class="pl-etiqueta" for="pl-interlineado">Interlineado</label>
                                <select id="pl-interlineado" class="pl-campo-form" x-model.number="formato.interlineado" x-on:change="aplicarFormato()">
                                    <option value="1">Sencillo</option>
                                    <option value="1.15">1.15</option>
                                    <option value="1.5">1.5</option>
                                    <option value="2">Doble</option>
                                </select>
                            </div>
                            <div>
                                <label class="pl-etiqueta" for="pl-espacio">Entre párrafos</label>
                                <select id="pl-espacio" class="pl-campo-form" x-model.number="formato.espacio" x-on:change="aplicarFormato()">
                                    <option value="0">0 pt</option>
                                    <option value="4">4 pt</option>
                                    <option value="6">6 pt</option>
                                    <option value="8">8 pt</option>
                                    <option value="10">10 pt</option>
                                    <option value="12">12 pt</option>
                                </select>
                            </div>
                        </div>
                        <label class="pl-etiqueta" for="pl-sangria">Sangría de la primera línea</label>
                        <select id="pl-sangria" class="pl-campo-form" x-model.number="formato.sangria" x-on:change="aplicarFormato()">
                            <option value="0">Sin sangría</option>
                            <option value="0.63">0.63 cm</option>
                            <option value="1.25">1.25 cm</option>
                        </select>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>Tamaño de la hoja</h3>
                        <select id="pl-hoja" class="pl-campo-form" aria-label="Tamaño de la hoja" x-model="hoja" x-on:change="aplicarHoja()">
                            <template x-for="(h, clave) in hojas" :key="clave">
                                <option :value="clave" x-text="h.nombre" :selected="clave === hoja"></option>
                            </template>
                        </select>
                        <p class="pl-ayuda">Los márgenes, el encabezado y el pie siguen siendo los del diseño.</p>
                    </div>

                    <div class="pl-seccion-lat">
                        <button type="button" class="pl-boton pl-ancho" x-on:click="guardarPreferencias()" :disabled="guardando || ! sinGuardar()">
                            <x-filament::icon icon="heroicon-o-bookmark" />
                            <span x-text="sinGuardar() ? 'Guardar mis preferencias' : 'Preferencias guardadas'"></span>
                        </button>
                        <button type="button" class="pl-boton pl-secundario pl-ancho" style="margin-top: .5rem" x-on:click="restablecerFormato()">Restablecer formato</button>
                        <p class="pl-ayuda">Guarda la letra, el espaciado, el tamaño de hoja y las firmas marcadas para la próxima vez.</p>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>
                            Diseño de la hoja
                            <span class="pl-boton pl-secundario pl-subir" :class="{ 'opacity-50': subiendo }" title="Cargar un diseño de Word (.docx)">
                                <span x-text="subiendo === 'disenos' ? 'Cargando…' : 'Cargar Word'"></span>
                                <input type="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" :disabled="subiendo" x-on:change="subir('disenos', $event)">
                            </span>
                        </h3>
                        <div class="pl-disenos">
                            <button type="button" class="pl-diseno" :class="{ 'pl-activa': diseno === '' }" x-on:click="elegirDiseno('')">
                                <div class="pl-miniatura"><div class="pl-blanca-mini" style="position: static; width: 100%">Hoja en blanco</div></div>
                                <span>Sin diseño</span>
                            </button>
                            <template x-for="d in archivos.disenos" :key="d.archivo + d.version">
                                <div class="pl-diseno" role="button" tabindex="0" :class="{ 'pl-activa': diseno === d.archivo }" :title="d.nombre"
                                    x-on:click="elegirDiseno(d.archivo)" x-on:keydown.enter="elegirDiseno(d.archivo)">
                                    <button type="button" class="pl-quitar" title="Eliminar este diseño" x-show="! d.predeterminado" x-on:click.stop="eliminar('disenos', d.archivo, d.nombre)">×</button>
                                    <div class="pl-miniatura" :data-miniatura="d.archivo"><div class="pl-blanca-mini" style="position: static; width: 100%">Cargando…</div></div>
                                    <span x-text="d.nombre"></span>
                                </div>
                            </template>
                        </div>
                        <p class="pl-ayuda">El encabezado y el pie de página del Word quedan de fondo. El documento debe tener una sola hoja; se guarda en la carpeta <code>designs</code> del sistema. El diseño predeterminado no se puede eliminar.</p>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>
                            Texto predeterminado
                            <span class="pl-boton pl-secundario pl-subir" title="Cargar un texto en Markdown (.md)">
                                <span x-text="subiendo === 'textos' ? 'Cargando…' : 'Cargar .md'"></span>
                                <input type="file" accept=".md,.markdown,text/markdown" :disabled="subiendo" x-on:change="subir('textos', $event)">
                            </span>
                        </h3>
                        <div class="pl-archivos">
                            <template x-for="t in archivos.textos" :key="t.archivo">
                                <div class="pl-archivo">
                                    <span x-text="t.nombre" :title="t.archivo"></span>
                                    <small x-show="t.archivo === texto">en uso</small>
                                    <a class="pl-bajar" :href="urlMarkdown('textos', t.archivo)" :download="t.archivo" title="Descargar este .md"><x-filament::icon icon="heroicon-o-arrow-down-tray" /></a>
                                    <button type="button" class="pl-quitar" title="Eliminar este texto" x-show="! t.predeterminado" x-on:click="eliminar('textos', t.archivo, t.nombre)">×</button>
                                    <span class="pl-fijo" x-show="t.predeterminado" title="Archivo predeterminado: no se puede eliminar"><x-filament::icon icon="heroicon-o-lock-closed" /></span>
                                </div>
                            </template>
                            <p class="pl-ayuda" x-show="archivos.textos.length === 0" style="margin: 0">No hay textos cargados; se usa uno básico.</p>
                        </div>
                        <p class="pl-ayuda">Los espacios entre corchetes se llenan solos: <code>[Nombre del Estudiante]</code>, <code>[Sección del Estudiante]</code>, <code>[Jornada]</code>, <code>[Código del Estudiante]</code>, <code>[Fecha]</code>, <code>[Categoría de la falta]</code>, <code>[Reincidencia]</code>… <code>[Motivo]</code> marca dónde va el texto del motivo y <code>[Firmas]</code>, los espacios para firmar.</p>
                    </div>

                    <div class="pl-seccion-lat">
                        <h3>
                            Motivos precargados
                            <span class="pl-boton pl-secundario pl-subir" title="Cargar motivos en Markdown (.md)">
                                <span x-text="subiendo === 'motivos' ? 'Cargando…' : 'Cargar .md'"></span>
                                <input type="file" accept=".md,.markdown,text/markdown" :disabled="subiendo" x-on:change="subir('motivos', $event)">
                            </span>
                        </h3>
                        <div class="pl-archivos">
                            <template x-for="m in archivos.motivos" :key="m.archivo">
                                <div class="pl-archivo">
                                    <span x-text="m.nombre" :title="m.archivo"></span>
                                    <small x-text="m.motivos.length === 1 ? '1 motivo' : m.motivos.length + ' motivos'"></small>
                                    <a class="pl-bajar" :href="urlMarkdown('motivos', m.archivo)" :download="m.archivo" title="Descargar este .md"><x-filament::icon icon="heroicon-o-arrow-down-tray" /></a>
                                    <button type="button" class="pl-quitar" title="Eliminar estos motivos" x-show="! m.predeterminado" x-on:click="eliminar('motivos', m.archivo, m.nombre)">×</button>
                                    <span class="pl-fijo" x-show="m.predeterminado" title="Archivo predeterminado: no se puede eliminar"><x-filament::icon icon="heroicon-o-lock-closed" /></span>
                                </div>
                            </template>
                            <p class="pl-ayuda" x-show="archivos.motivos.length === 0" style="margin: 0">No hay motivos cargados.</p>
                        </div>
                        <p class="pl-ayuda">Cada motivo empieza con una línea <code># Título del motivo</code> (el nombre que se ve en las opciones) y debajo va el texto que se agrega al documento.</p>
                    </div>
                </div>
            </aside>

            {{-- Vista previa de la hoja --}}
            <div class="pl-marco" data-pl="marco">
                <div class="pl-lienzo" data-pl="lienzo" :style="`zoom: ${zoom}`">
                    <div class="pl-cargando">Cargando la hoja…</div>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
