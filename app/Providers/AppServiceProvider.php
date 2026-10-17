<?php

namespace App\Providers;

use App\Neo4j\Neo4jHttp;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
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
        // composer dev levanta también el servidor WebSocket del panel diario.
        if ($this->app->runningInConsole()) {
            DevCommands::artisan('reverb:start', 'reverb');
        }
    }
}
