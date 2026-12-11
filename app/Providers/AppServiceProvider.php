<?php

namespace App\Providers;

use App\Enums\TipoBitacora;
use App\Models\Carrera;
use App\Models\CategoriaIncidenciaActitudinal;
use App\Models\Estudiante;
use App\Models\GradoSeccion;
use App\Models\Jornada;
use App\Models\NivelAcademico;
use App\Models\User;
use App\Neo4j\Neo4jHttp;
use App\Observers\BitacoraEstructura;
use App\Observers\BitacoraEstudiante;
use App\Support\Bitacora;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->confiarEnProxies();

        $this->app->singleton(Neo4jHttp::class, fn () => new Neo4jHttp(
            (string) config('services.neo4j.url'),
            (string) config('services.neo4j.usuario'),
            (string) config('services.neo4j.clave'),
            (string) config('services.neo4j.base'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // El logo de los reportes se sirve desde la misma dirección con la que se
        // abrió el sistema (APP_URL puede ser otra: localhost, la IP o el dominio).
        if (! $this->app->runningInConsole()) {
            config(['filesystems.disks.reportes.url' => asset('img/reportes')]);
        }

        // composer dev levanta también el servidor WebSocket del panel diario.
        if ($this->app->runningInConsole()) {
            DevCommands::artisan('reverb:start', 'reverb');
        }

        $this->bitacora();
    }

    /**
     * Detrás de un túnel HTTPS (ngrok, Cloudflare Tunnel) o un proxy: con
     * TRUSTED_PROXIES Laravel lee X-Forwarded-Proto y arma los enlaces (scripts
     * de Livewire, fuentes, formularios, redirecciones) con https://. Va aquí y
     * no en bootstrap/app.php porque allí el .env todavía no se ha cargado, y en
     * register() para que la petición ya sea https cuando los paneles de
     * Filament arman sus enlaces.
     */
    protected function confiarEnProxies(): void
    {
        $proxies = trim((string) config('app.trusted_proxies'));

        if ($proxies === '') {
            return;
        }

        TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));

        if (! $this->app->runningInConsole()) {
            (new TrustProxies)->handle($this->app['request'], fn ($request) => null);
        }
    }

    /** Lo que se anota en Administración > Bitácora fuera de los sp_* y de UsuarioDocenteService. */
    protected function bitacora(): void
    {
        Estudiante::observe(BitacoraEstudiante::class);

        foreach ([Jornada::class, GradoSeccion::class, NivelAcademico::class, Carrera::class, CategoriaIncidenciaActitudinal::class] as $modelo) {
            $modelo::observe(BitacoraEstructura::class);
        }

        Event::listen(Login::class, function (Login $evento) {
            $usuario = $evento->user;

            Bitacora::registrar(TipoBitacora::SesionIniciada, "{$usuario->name} inició sesión", [
                'Usuario' => "{$usuario->name} ({$usuario->email})",
                'Roles' => $usuario instanceof User ? $usuario->roles()->pluck('name')->implode(', ') : null,
                'Recordar sesión' => $evento->remember,
            ], ['user_id' => $usuario->getAuthIdentifier()], usuario: $usuario->email);
        });

        Event::listen(Failed::class, function (Failed $evento) {
            $correo = (string) ($evento->credentials['email'] ?? '');

            Bitacora::registrar(TipoBitacora::AccesoFallido, "Intento de entrar con {$correo} rechazado", [
                'Correo usado' => $correo,
                'Motivo' => $evento->user ? 'Contraseña incorrecta' : 'El correo no está registrado',
            ], usuario: $correo ?: null);
        });
    }
}
