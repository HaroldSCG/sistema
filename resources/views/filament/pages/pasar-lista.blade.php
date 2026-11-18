@php
    use App\Filament\Pages\PasarLista;
    use App\Services\ListaAsistenciaService;
    use Illuminate\Support\Carbon;

    $matriz = $this->matriz();
    $fechas = $matriz['fechas'];
    $filas = $matriz['filas'];
    $hoy = $matriz['hoy'];
    $editar = $this->puedeEditar();
    $seccion = $this->seccionActual();

    // Un ícono por estado; se dibujan una vez (sprite) y cada celda los usa con <use>.
    $iconos = [
        'presente' => 'heroicon-m-check',
        'tarde' => 'heroicon-m-clock',
        'ausente' => 'heroicon-m-x-mark',
        'suspendido' => 'heroicon-m-no-symbol',
        'justificado' => 'heroicon-m-document-check',
        'sin_registro' => 'heroicon-m-minus',
    ];
    $nombres = [
        'presente' => 'Presente',
        'tarde' => 'Tarde',
        'ausente' => 'Ausente',
        'suspendido' => 'Suspendido',
        'justificado' => 'Justificado',
        'sin_registro' => 'Sin registro',
        'futuro' => 'Día por venir',
        'fuera' => 'No inscrito en la sección',
    ];

    // Encabezado de meses: [texto, columnas].
    $meses = [];
    foreach ($fechas as ['fecha' => $f]) {
        $mes = ucfirst(Carbon::parse($f)->translatedFormat('F Y'));
        if ($meses !== [] && $meses[array_key_last($meses)][0] === $mes) {
            $meses[array_key_last($meses)][1]++;
        } else {
            $meses[] = [$mes, 1];
        }
    }

    $titulo = function (string $fecha, array $celda) use ($nombres): string {
        $partes = [PasarLista::fechaLarga($fecha), $nombres[$celda['clave']] ?? ''];
        if (! empty($celda['hora'])) $partes[] = $celda['hora'];
        if (! empty($celda['metodo'])) $partes[] = 'Método: '.$celda['metodo'];
        if (! empty($celda['por_justificacion'])) $partes[] = 'Justificación aprobada';
        if (! empty($celda['justificacion_pendiente'])) $partes[] = 'Justificación pendiente';
        if (! empty($celda['corregida'])) $partes[] = 'Corregida';
        if (! empty($celda['pendiente_cierre'])) $partes[] = 'Se registra al cierre del día';
        if (($celda['suspension'] ?? null) === 'suspendido') $partes[] = 'Suspensión programada';
        if (($celda['suspension'] ?? null) === 'justificado') $partes[] = 'Permiso justificado programado';
        if (! empty($celda['observacion'])) $partes[] = $celda['observacion'];

        return implode(' · ', array_filter($partes));
    };
@endphp

<x-filament-panels::page>
    <div wire:poll.{{ $this->segundosSondeo() }}s="actualizarEnVivo" class="hidden" aria-hidden="true"></div>

    <svg width="0" height="0" style="position: absolute;" aria-hidden="true">
        @foreach ($iconos as $clave => $icono)
            <symbol id="lista-i-{{ $clave }}" viewBox="0 0 20 20">{!! svg($icono)->contents() !!}</symbol>
        @endforeach
    </svg>

    <x-filament::section>
        <div class="lista-filtros">
            <label class="lista-filtro">
                <span>Año</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="anio">
                        @foreach ($this->anios() as $valor => $texto)
                            <option value="{{ $valor }}">{{ $texto }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label class="lista-filtro lista-filtro-ancho">
                <span>Sección</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="seccion">
                        <option value="">Elija una sección</option>
                        @foreach ($this->secciones() as $valor => $texto)
                            <option value="{{ $valor }}">{{ $texto }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label class="lista-filtro">
                <span>Días</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="bimestre">
                        <option value="0">Todo el año</option>
                        @foreach ([1, 2, 3, 4] as $b)
                            <option value="{{ $b }}">Bimestre {{ $b }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        </div>

        @if ($seccion)
            <p class="lista-ayuda">
                {{ $this->textoVentana() }}
                @if ($editar)
                    Haga clic en una celda para marcar la llegada o corregir, o en el encabezado de un día para marcar a todos los que faltan.
                @else
                    Solo lectura.
                @endif
            </p>
        @endif

        <div class="lista-leyenda" aria-label="Leyenda">
            @foreach (['presente', 'tarde', 'ausente', 'suspendido', 'justificado', 'sin_registro', 'futuro'] as $clave)
                <span class="lista-leyenda-item">
                    <span class="lista-celda-muestra lista-{{ $clave }}">
                        @isset($iconos[$clave])<svg class="lista-i"><use href="#lista-i-{{ $clave }}" /></svg>@endisset
                    </span>
                    {{ $nombres[$clave] }}
                </span>
            @endforeach
        </div>
    </x-filament::section>

    @if (! $seccion)
        <div class="lista-vacia">Elija una sección para ver su asistencia.</div>
    @elseif ($fechas === [])
        <div class="lista-vacia">La jornada de esta sección no tiene días lectivos configurados {{ $this->bimestre ? 'en ese bimestre' : 'en el año' }}.</div>
    @elseif ($filas === [])
        <div class="lista-vacia">No hay estudiantes inscritos en esta sección en esas fechas.</div>
    @else
        <div
            wire:key="lista-{{ $this->seccion }}-{{ $this->bimestre }}"
            class="lista-contenedor"
            x-data="{
                init() {
                    // Abre la tabla en el día de hoy (o en el último día pasado).
                    this.$nextTick(() => {
                        const marca = this.$el.querySelector('[data-hoy]')
                        const nombre = this.$el.querySelector('th.lista-nombre')
                        if (marca) this.$el.scrollLeft = Math.max(0, marca.offsetLeft - (nombre?.offsetWidth ?? 0) - 4 * marca.offsetWidth)
                    })
                },
                abrir(evento) {
                    const celda = evento.target.closest('[data-accion]')
                    if (! celda) return
                    const datos = celda.dataset
                    if (datos.accion === 'marcar') this.$wire.mountAction('marcar', { estudiante: Number(datos.e), fecha: datos.f })
                    if (datos.accion === 'corregir') this.$wire.mountAction('corregir', { asistencia: Number(datos.a) })
                    if (datos.accion === 'marcarDia') this.$wire.mountAction('marcarDia', { fecha: datos.f })
                },
            }"
            x-on:click="abrir($event)"
        >
            <table class="lista-tabla">
                <thead>
                    <tr class="lista-fila-meses">
                        <th class="lista-nombre lista-esquina" rowspan="2" scope="col">
                            Estudiante <span class="lista-conteo">{{ count($filas) }}</span>
                        </th>
                        @foreach ($meses as [$mes, $columnas])
                            <th colspan="{{ $columnas }}" class="lista-mes" scope="colgroup"><span>{{ $mes }}</span></th>
                        @endforeach
                        <th rowspan="2" class="lista-alternar-th">
                            <button type="button" class="lista-alternar" wire:click="alternarTotales"
                                title="{{ $this->verTotales ? 'Ocultar totales' : 'Ver totales' }}"
                                aria-expanded="{{ $this->verTotales ? 'true' : 'false' }}">
                                <x-filament::icon :icon="$this->verTotales ? 'heroicon-m-chevron-double-left' : 'heroicon-m-chevron-double-right'" class="lista-i" />
                                <span class="lista-oculto">Totales</span>
                            </button>
                        </th>
                        @if ($this->verTotales)
                            <th colspan="6" class="lista-mes lista-totales-grupo" scope="colgroup">Totales</th>
                        @endif
                    </tr>
                    <tr class="lista-fila-dias">
                        @php $marcado = false; @endphp
                        @foreach ($fechas as $i => ['fecha' => $f, 'bimestre' => $b])
                            @php
                                $dia = Carbon::parse($f);
                                // Se marca hoy o, si hoy no es lectivo, el último día pasado.
                                $esHoy = ! $marcado && ($f === $hoy || ($f < $hoy && (($fechas[$i + 1]['fecha'] ?? '9999') > $hoy)));
                                $marcado = $marcado || $esHoy;
                                $nuevoBimestre = $i > 0 && $fechas[$i - 1]['bimestre'] !== $b;
                                $clic = $editar && $f <= $hoy;
                            @endphp
                            <th scope="col"
                                @class(['lista-dia', 'lista-dia-hoy' => $f === $hoy, 'lista-dia-futuro' => $f > $hoy, 'lista-bimestre' => $nuevoBimestre, 'lista-clic' => $clic])
                                @if ($esHoy) data-hoy @endif
                                @if ($clic) data-accion="marcarDia" data-f="{{ $f }}" title="{{ PasarLista::fechaLarga($f) }} · Bimestre {{ $b }} · Marcar a los que faltan" @else title="{{ PasarLista::fechaLarga($f) }} · Bimestre {{ $b }}" @endif
                            >
                                <span class="lista-dia-semana">{{ mb_substr($dia->translatedFormat('D'), 0, 2) }}</span>
                                <span class="lista-dia-numero">{{ $dia->day }}</span>
                            </th>
                        @endforeach
                        @if ($this->verTotales)
                            <th class="lista-total-th lista-presente-t" title="Presentes">P</th>
                            <th class="lista-total-th lista-tarde-t" title="Tardes">T</th>
                            <th class="lista-total-th lista-ausente-t" title="Ausentes">A</th>
                            <th class="lista-total-th lista-suspendido-t" title="Suspendidos">S</th>
                            <th class="lista-total-th lista-justificado-t" title="Justificados">J</th>
                            <th class="lista-total-th" title="Asistencia: presentes y tardes entre los días que cuentan (sin suspendidos ni justificados)">%</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($filas as $fila)
                        <tr wire:key="fila-{{ $fila['id'] }}">
                            <th scope="row" class="lista-nombre">
                                <span class="lista-nombre-texto">{{ $fila['nombre'] }}</span>
                                <span class="lista-codigo">{{ $fila['codigo'] }}@if ($fila['nota']) · {{ $fila['nota'] }}@endif</span>
                            </th>
                            @foreach ($fechas as $i => ['fecha' => $f, 'bimestre' => $b])
                                @php
                                    $celda = $fila['celdas'][$f];
                                    $clave = $celda['clave'];
                                    $accion = null;
                                    if ($editar && ! empty($celda['editable']) && $fila['nota'] === null) {
                                        $accion = isset($celda['id']) ? 'corregir' : 'marcar';
                                    }
                                    $nuevoBimestre = $i > 0 && $fechas[$i - 1]['bimestre'] !== $b;
                                @endphp
                                <td
                                    @class(['lista-celda', "lista-{$clave}", 'lista-dia-hoy' => $f === $hoy, 'lista-bimestre' => $nuevoBimestre, 'lista-clic' => $accion, 'lista-pendiente' => ! empty($celda['pendiente_cierre'])])
                                    title="{{ $titulo($f, $celda) }}"
                                    @if ($accion === 'corregir') data-accion="corregir" data-a="{{ $celda['id'] }}" @elseif ($accion === 'marcar') data-accion="marcar" data-e="{{ $fila['id'] }}" data-f="{{ $f }}" @endif
                                >
                                    @isset($iconos[$clave])
                                        <svg class="lista-i" aria-hidden="true"><use href="#lista-i-{{ $clave }}" /></svg>
                                    @elseif (! empty($celda['suspension']))
                                        <span class="lista-punto lista-punto-{{ $celda['suspension'] }}"></span>
                                    @endisset
                                    @if (! empty($celda['justificacion_pendiente']))<span class="lista-marca-pendiente"></span>@endif
                                    <span class="lista-oculto">{{ $nombres[$clave] ?? '' }}</span>
                                </td>
                            @endforeach
                            <td class="lista-alternar-td"></td>
                            @if ($this->verTotales)
                                @foreach (ListaAsistenciaService::CLAVES as $clave)
                                    <td class="lista-total lista-{{ $clave }}-t">{{ $fila['totales'][$clave] }}</td>
                                @endforeach
                                <td class="lista-total lista-porcentaje">{{ $fila['totales']['porcentaje'] === null ? '—' : number_format($fila['totales']['porcentaje'], 1).'%' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <x-filament-actions::modals />
</x-filament-panels::page>
