<?php

namespace App\Providers;

use App\Session\RosterSessionManager;
use App\Support\RequestMemo;
use App\Support\SchemaCache;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped, not singleton: the schema cannot change while one request is
        // being served, but it certainly can between requests, and a scoped
        // binding is discarded at the end of each request and each queue job.
        $this->app->scoped(SchemaCache::class);
        $this->app->scoped(RequestMemo::class);

        // The session roster is stored by reference, not copied into every
        // saved session (App\Support\SessionRoster).
        $this->app->singleton('session', fn ($app) => new RosterSessionManager($app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // <script @nonce>: the response's Content-Security-Policy nonce
        // (App\Http\Middleware\SecurityHeaders). The policy runs only inline
        // scripts that carry it, so one injected into a page does not run.
        Blade::directive('nonce', fn () => '<?php echo \'nonce="\'.e(\Illuminate\Support\Facades\Vite::cspNonce()).\'"\'; ?>');
    }
}
