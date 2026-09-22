<x-filament-panels::page>
    <div class="grid gap-4">
        <x-filament::section heading="Registro manual de asistencia">
            <div class="grid md:grid-cols-3 gap-4">
                <select class="fi-input block w-full rounded-lg border-gray-300"><option>Seleccione estudiante</option></select>
                <input class="fi-input block w-full rounded-lg border-gray-300" type="date" />
                <input class="fi-input block w-full rounded-lg border-gray-300" type="time" />
                <select class="fi-input block w-full rounded-lg border-gray-300"><option>Presente</option><option>Ausente</option><option>Tarde</option><option>Justificada</option></select>
                <select class="fi-input block w-full rounded-lg border-gray-300"><option>Manual</option></select>
                <button class="fi-btn fi-btn-color-primary fi-size-md" type="button">Registrar</button>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
