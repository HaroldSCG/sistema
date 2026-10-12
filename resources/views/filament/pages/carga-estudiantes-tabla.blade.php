{{--
    Tabla editable de Carga de estudiantes. Usa las clases de la tabla del
    Repeater de Filament para verse igual, pero es HTML simple: así se dibuja
    rápido aunque tenga cientos de filas. Cada celda se guarda al salir de
    ella y entonces se recalcula el estado de carga de todas las filas.
--}}
@php
    $iconoQuitar = \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::Trash);
    $columnas = [
        'codigo' => ['Código personal', 20],
        'nombre' => ['Nombre', 50],
        'apellido' => ['Apellido', 50],
    ];
@endphp

<div class="fi-fo-table-repeater">
    <table>
        <thead>
            <tr>
                <th scope="col" style="width: 11rem">Código personal</th>
                <th scope="col">Nombre</th>
                <th scope="col">Apellido</th>
                <th scope="col" style="width: 22rem">Estado de carga</th>
                <th scope="col" class="fi-fo-table-repeater-empty-header-cell"><span class="fi-sr-only">Quitar</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($filas as $clave => $fila)
                <tr wire:key="fila-{{ $clave }}">
                    @foreach ($columnas as $campo => [$titulo, $largo])
                        <td>
                            <div @class(['fi-input-wrp', 'fi-disabled' => $enCarga])>
                                <div class="fi-input-wrp-content-ctn">
                                    <input
                                        type="text"
                                        class="fi-input"
                                        maxlength="{{ $largo }}"
                                        placeholder="{{ $titulo }}"
                                        aria-label="{{ $titulo }}, fila {{ $loop->parent->iteration }}"
                                        wire:model.live.blur="filas.{{ $clave }}.{{ $campo }}"
                                        @disabled($enCarga)
                                    >
                                </div>
                            </div>
                        </td>
                    @endforeach
                    <td>
                        <span @class([
                            'fi-badge fi-size-md fi-color fi-text-color-700 dark:fi-text-color-200',
                            $fila['estado'] === $lista ? 'fi-color-success' : 'fi-color-danger',
                        ])>
                            <span class="fi-badge-label-ctn">
                                <span class="fi-badge-label" style="white-space: normal">{{ $fila['estado'] }}</span>
                            </span>
                        </span>
                    </td>
                    <td>
                        <div class="fi-fo-table-repeater-actions">
                            <button
                                type="button"
                                title="Quitar fila"
                                aria-label="Quitar fila {{ $loop->iteration }}"
                                wire:click="quitarFila('{{ $clave }}')"
                                class="fi-icon-btn fi-size-sm fi-color fi-color-danger fi-text-color-600 hover:fi-text-color-500 dark:fi-text-color-400 dark:hover:fi-text-color-300"
                                @disabled($enCarga)
                            >
                                {{ $iconoQuitar }}
                            </button>
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="fi-fo-table-repeater-add">
        <x-filament::button color="gray" wire:click="agregarFila" :disabled="$enCarga">
            Agregar fila
        </x-filament::button>
    </div>
</div>
