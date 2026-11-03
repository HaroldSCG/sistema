{{-- Detalle de un movimiento de la bitácora (modal "Ver"). --}}
@php
    use App\Filament\Resources\EstudianteResource;

    $idEstudiante = $registro->datos['ID_estudiante'] ?? null;
    $nivel = ['error' => 'Error', 'aviso' => 'Aviso'][$registro->nivel] ?? 'Informativo';
@endphp

<div style="display: grid; gap: 1rem;">
    @if ($registro->nivel !== 'info')
        <div>
            <x-filament::badge :color="$registro->nivel === 'error' ? 'danger' : 'warning'">{{ $nivel }}</x-filament::badge>
        </div>
    @endif

    <p style="font-size: 1rem; font-weight: 600; line-height: 1.4;">{{ $registro->descripcion }}</p>

    <dl style="display: grid; grid-template-columns: max-content 1fr; gap: .25rem 1rem; font-size: .875rem;">
        <dt style="color: var(--gray-500);">Fecha y hora</dt>
        <dd>{{ $registro->fecha->format('d/m/Y H:i:s') }}</dd>
        <dt style="color: var(--gray-500);">Usuario</dt>
        <dd>{{ $registro->usuario ?? '—' }}</dd>
        @if ($registro->ip)
            <dt style="color: var(--gray-500);">IP</dt>
            <dd>{{ $registro->ip }}</dd>
        @endif
    </dl>

    @if (filled($registro->comentario))
        <div>
            <p style="font-size: .875rem; font-weight: 600; margin-bottom: .375rem;">Comentario</p>
            <pre style="white-space: pre-wrap; word-break: break-word; font-family: {{ $registro->apartado === 'sistema' ? 'ui-monospace, SFMono-Regular, Menlo, monospace' : 'inherit' }}; font-size: .8125rem; line-height: 1.5; padding: .75rem 1rem; border-radius: .5rem; background: color-mix(in oklab, var(--gray-500) 8%, transparent); border: 1px solid color-mix(in oklab, var(--gray-500) 22%, transparent); max-height: 24rem; overflow: auto;">{{ $registro->comentario }}</pre>
        </div>
    @endif

    @if ($idEstudiante && EstudianteResource::canViewAny())
        <div>
            <x-filament::link :href="EstudianteResource::getUrl('view', ['record' => $idEstudiante])" icon="heroicon-m-arrow-top-right-on-square">
                Abrir la ficha del estudiante
            </x-filament::link>
        </div>
    @endif
</div>
