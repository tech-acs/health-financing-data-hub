<?php

namespace App\Providers;

use App\Contracts\SimulatorRunner;
use App\Http\Middleware\RequireActiveAccountingRound;
use App\Models\User;
use App\Services\UnavailableSimulatorRunner;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SimulatorRunner::class, UnavailableSimulatorRunner::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Livewire::addPersistentMiddleware([RequireActiveAccountingRound::class]);

        RateLimiter::for('indicator-api', fn (Request $request): Limit => Limit::perMinute(60)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));

        Event::listen(Login::class, function (Login $event): void {
            if (! request()->hasSession() || ! $event->user instanceof User) {
                return;
            }

            if ($event->user->country_code === config('health_financing.instance.country_code')) {
                request()->session()->put('country_scope', $event->user->country_code);
            }
        });
    }
}
