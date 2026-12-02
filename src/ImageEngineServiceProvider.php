<?php

namespace Shabrani\ImageEngine;

use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Shabrani\ImageEngine\Console\PruneMedia;

class ImageEngineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/image-engine.php', 'image-engine');
    }

    public function boot(): void
    {
        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->commands([PruneMedia::class]);

            $this->publishes([
                __DIR__.'/../config/image-engine.php' => config_path('image-engine.php'),
            ], 'image-engine-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'image-engine-migrations');
        }
    }

    private function registerRoutes(): void
    {
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        foreach (['session', 'token'] as $group) {
            $routes = config("image-engine.routes.{$group}");

            if ($routes === null) {
                continue;
            }

            Route::prefix($routes['prefix'])
                ->middleware($routes['middleware'])
                ->group(__DIR__."/../routes/{$group}.php");
        }
    }
}
