<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\EnsureUserIsActive;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Force HTTPS in production
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // Livewire actions post to /livewire/update, which skips route middleware
        // unless it is registered here. Without this, a suspended user or a removed
        // admin with a page already open could keep using it.
        Livewire::addPersistentMiddleware([
            EnsureUserIsActive::class,
            AdminMiddleware::class,
        ]);
    }
}
