{{--
    Pestañas de un tablero de Analítica (App\Filament\Analitica\TableroAnalitica):
    un botón por pestaña y, debajo, una frase con lo que muestra la abierta.
    Cambiar de pestaña conserva los filtros y solo consulta la pestaña nueva.
--}}
<div class="flex flex-col gap-2">
    <x-filament::tabs label="Vistas del tablero">
        @foreach ($pestanas as $clave => [$etiqueta, $ayuda])
            <x-filament::tabs.item
                :active="$activa === $clave"
                wire:click="verPestana('{{ $clave }}')"
                wire:loading.attr="disabled"
            >
                {{ $etiqueta }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if (isset($pestanas[$activa]))
        <p class="px-1 text-sm text-gray-600 dark:text-gray-400">{{ $pestanas[$activa][1] }}</p>
    @endif
</div>
