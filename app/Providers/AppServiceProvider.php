<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        // Enforce skema HTTPS bila aplikasi diakses melalui reverse proxy / tunnel SSL atau APP_URL berawalan https://
        if (
            str_starts_with(config('app.url', ''), 'https://') ||
            request()->header('x-forwarded-proto') === 'https' ||
            request()->server('HTTP_X_FORWARDED_PROTO') === 'https' ||
            request()->server('HTTPS') === 'on'
        ) {
            URL::forceScheme('https');
        }

        // Terapkan konfigurasi notifikasi global dari basis data sistem
        \App\Core\Notifications\Services\PlatformNotificationService::applyRuntimeConfig();

        // Terapkan konfigurasi penyedia AI platform global dari basis data sistem
        \App\Core\AI\Services\PlatformAiService::applyRuntimeConfig();
    }
}
