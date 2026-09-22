<x-filament-panels::page>
    <div class="grid gap-4 md:grid-cols-2">
        <x-filament::section heading="Área para lector QR">
            <div class="h-48 rounded-lg border border-dashed flex items-center justify-center text-sm text-gray-500">Escáner QR (esqueleto)</div>
        </x-filament::section>
        <x-filament::section heading="Confirmación de registro">
            <ul class="space-y-2 text-sm">
                <li><strong>Estudiante identificado:</strong> Pendiente</li>
                <li><strong>Fecha:</strong> {{ now()->toDateString() }}</li>
                <li><strong>Hora:</strong> {{ now()->format('H:i') }}</li>
                <li><strong>Estado:</strong> Presente</li>
                <li><strong>Confirmación:</strong> Sin registrar</li>
            </ul>
        </x-filament::section>
    </div>
</x-filament-panels::page>
