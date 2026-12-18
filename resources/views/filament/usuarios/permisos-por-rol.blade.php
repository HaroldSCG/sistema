{{--
    Usuarios y roles > Permisos por rol: permisos en filas, roles en
    columnas. $permisos (Livewire) guarda lo marcado por clave de columna.
    Base: marcado y bloqueado. No aplica (lo del docente en otros roles): raya.
--}}
@php
    use App\Enums\Permiso;
@endphp

<div class="permisos-contenedor">
    <table class="permisos-tabla">
        <thead>
            <tr>
                <th scope="col" class="permisos-nombre">Permiso</th>
                @foreach ($columnas as $clave => $columna)
                    <th scope="col" class="permisos-rol">{{ $columna }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($permisosLista as $permiso)
                @if ($permiso === Permiso::SusSecciones)
                    <tr class="permisos-grupo">
                        <th scope="rowgroup" colspan="{{ count($columnas) + 1 }}">Del docente guía (solo con sus secciones asignadas)</th>
                    </tr>
                @endif
                <tr wire:key="permiso-{{ $permiso->value }}">
                    <th scope="row" class="permisos-nombre">{{ $permiso->etiqueta() }}</th>
                    @foreach ($columnas as $clave => $columna)
                        <td class="permisos-celda">
                            @if ($permiso->esBase($columna))
                                <label title="De base: {{ $columna }} lo tiene siempre">
                                    <input type="checkbox" class="fi-checkbox-input" checked disabled
                                        aria-label="{{ $permiso->etiqueta() }} — {{ $columna }} (de base)" />
                                    <x-filament::icon icon="heroicon-m-lock-closed" class="permisos-candado" />
                                </label>
                            @elseif ($permiso->configurable($columna))
                                <label>
                                    <input type="checkbox" class="fi-checkbox-input"
                                        value="{{ $permiso->value }}"
                                        wire:model="permisos.{{ $clave }}"
                                        aria-label="{{ $permiso->etiqueta() }} — {{ $columna }}" />
                                    {{-- Mismo ancho que el candado, para que las casillas queden alineadas. --}}
                                    <span class="permisos-candado" aria-hidden="true"></span>
                                </label>
                            @else
                                <span class="permisos-no-aplica" title="Solo aplica al docente guía">—</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
