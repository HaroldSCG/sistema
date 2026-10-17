{{--
    Manda a Bitácora > Sistema los errores que el navegador muestra en la
    consola. Las páginas también pueden anotar algo con
    window.registrarEnBitacora('camara', 'mensaje', { pila: '…' }).
    Como mucho 10 por página abierta y sin repetir el mismo mensaje.
    Si las rutas están en caché de una versión anterior (php artisan
    optimize), la ruta no existe todavía: se omite sin romper el panel.
--}}
@if (auth()->check() && Illuminate\Support\Facades\Route::has('filament.admin.bitacora.navegador'))
    <script data-navigate-once>
        (() => {
            const url = {{ Illuminate\Support\Js::from(route('filament.admin.bitacora.navegador')) }}
            const vistos = new Set()
            let enviados = 0

            const enviar = (tipo, mensaje, extra = {}) => {
                mensaje = String(mensaje ?? '').trim().slice(0, 1000)

                if (! mensaje || enviados >= 10 || vistos.has(tipo + mensaje)) {
                    return
                }

                vistos.add(tipo + mensaje)
                enviados++

                fetch(url, {
                    method: 'POST',
                    keepalive: true,
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify({ tipo, mensaje, pagina: location.href, ...extra }),
                }).catch(() => {})
            }

            window.registrarEnBitacora = enviar

            window.addEventListener('error', (evento) => {
                const archivo = evento.filename ?? ''

                // Sin mensaje es un recurso que no cargó; de otro dominio, una extensión del navegador.
                if (! evento.message || evento.message === 'Script error.' || /ResizeObserver loop/.test(evento.message)
                    || (archivo && ! archivo.startsWith(location.origin))) {
                    return
                }

                enviar('error', evento.message, {
                    origen: archivo ? `${archivo}:${evento.lineno}:${evento.colno}` : null,
                    pila: evento.error?.stack?.slice(0, 4000) ?? null,
                })
            })

            window.addEventListener('unhandledrejection', (evento) => {
                const motivo = evento.reason

                enviar('error', motivo?.message ?? String(motivo), { pila: motivo?.stack?.slice(0, 4000) ?? null })
            })
        })()
    </script>
@endif
