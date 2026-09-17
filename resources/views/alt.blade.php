<!DOCTYPE html>
<html>
<head>
    <title>@yield('title')</title>
</head>

<body>

    <header>
        <h1>Mi Sistema</h1>
    </header>

    <nav>
        <h1>Hola, {{ $nombre }}</h1>
        <a href="/">Inicio</a>
        <a href="/usuarios">Usuarios</a>
        <a href="/reportes">Reportes</a>
    </nav>

    <main>
        @yield('content')
    </main>

    <footer>
        Sistema 2026
    </footer>

</body>
</html>