<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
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
