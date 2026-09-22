<x-filament-panels::page>
    <div class="grid gap-4">
        <x-filament::section :heading="$this->getTitle()" :description="$this->getDescription()">
            <div class="grid md:grid-cols-3 gap-4">
                <input class="fi-input block w-full rounded-lg border-gray-300" type="date" />
                <input class="fi-input block w-full rounded-lg border-gray-300" type="date" />
                <input class="fi-input block w-full rounded-lg border-gray-300" placeholder="Grado" />
                <input class="fi-input block w-full rounded-lg border-gray-300" placeholder="Sección" />
                <input class="fi-input block w-full rounded-lg border-gray-300" placeholder="Estudiante" />
                <div class="flex gap-2">
                    <button class="fi-btn fi-btn-color-primary fi-size-md" type="button">Consultar</button>
                    <button class="fi-btn fi-btn-color-gray fi-size-md" type="button">Exportar</button>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section heading="Resultados">
            <div class="text-sm text-gray-600">Área de resultados del reporte (datos de prueba).</div>
            <div class="mt-3 grid md:grid-cols-3 gap-2 text-sm">
                <div>Total de estudiantes: 0</div>
                <div>Presentes: 0</div>
                <div>Ausentes: 0</div>
                <div>Tardías: 0</div>
                <div>Justificadas: 0</div>
                <div>Porcentaje de asistencia: 0%</div>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
