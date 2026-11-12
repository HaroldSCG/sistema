<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $titulo }}</title>
    <style>
        @page { size: letter; margin: 1cm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #111; background: #fff; }
        .barra { display: flex; gap: 1rem; align-items: center; justify-content: space-between; padding: 1rem 1.5rem; border-bottom: 1px solid #ddd; }
        .barra h1 { margin: 0; font-size: 1.125rem; }
        .barra p { margin: .25rem 0 0; font-size: .875rem; color: #555; }
        .barra .acciones { display: flex; gap: .5rem; }
        .barra a { font: inherit; padding: .5rem 1rem; border-radius: .5rem; border: 1px solid #ccc; color: #111; text-decoration: none; }
        .barra button { font: inherit; padding: .5rem 1rem; border-radius: .5rem; border: 0; background: #d97706; color: #fff; cursor: pointer; }
        .hoja { display: grid; grid-template-columns: repeat(3, 6cm); gap: .5cm; justify-content: center; padding: 1cm 0; }
        .tarjeta { width: 6cm; padding: .4cm; border: 1px dashed #999; border-radius: .25cm; text-align: center; break-inside: avoid; page-break-inside: avoid; }
        .tarjeta svg { display: block; width: 4.4cm; height: 4.4cm; margin: 0 auto; shape-rendering: crispEdges; }
        .nombre { margin-top: .2cm; font-weight: 700; font-size: 11pt; line-height: 1.2; }
        .codigo { margin-top: .1cm; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12pt; letter-spacing: .05em; }
        .seccion { margin-top: .1cm; font-size: 8pt; color: #444; line-height: 1.2; }
        .vacio { padding: 2rem 1.5rem; color: #555; }
        @media print { .barra { display: none; } .hoja { padding: 0; } }
    </style>
</head>
<body>
    <div class="barra">
        <div>
            <h1>{{ $titulo }}</h1>
            <p>{{ count($tarjetas) === 1 ? '1 código' : count($tarjetas).' códigos' }}. Recorte por la línea punteada.</p>
        </div>
        @if ($tarjetas !== [])
            <div class="acciones">
                @isset ($descarga)
                    <a href="{{ $descarga }}" download>Descargar PNG (.zip)</a>
                @endisset
                <button type="button" onclick="window.print()">Imprimir</button>
            </div>
        @endif
    </div>

    @if ($tarjetas === [])
        <p class="vacio">La sección no tiene estudiantes activos con inscripción vigente hoy.</p>
    @else
        <main class="hoja">
            @foreach ($tarjetas as $tarjeta)
                <div class="tarjeta">
                    {!! $tarjeta['svg'] !!}
                    <div class="nombre">{{ $tarjeta['nombre'] }}</div>
                    <div class="codigo">{{ $tarjeta['codigo'] }}</div>
                    @if ($tarjeta['seccion'])
                        <div class="seccion">{{ $tarjeta['seccion'] }}</div>
                    @endif
                </div>
            @endforeach
        </main>
    @endif
</body>
</html>
