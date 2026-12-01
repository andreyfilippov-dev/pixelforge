<?php

namespace App\Providers;

use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PixelforgeClient::class, fn () => new PixelforgeClient(
            baseUrl: (string) config('services.pixelforge.base_url'),
            apiKey: config('services.pixelforge.api_key'),
            timeout: (int) config('services.pixelforge.timeout'),
            maxAttempts: (int) config('services.pixelforge.max_attempts'),
            maxRetryDelay: (int) config('services.pixelforge.max_retry_delay'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Per-endpoint rate limits with their own counters (the default "throttle:N,1" keys only by user, so all
        // endpoints shared one counter — e.g. the table's polling used up the generate limit).
        foreach ([
            'generate' => 20,       // POST /generate
            'generations' => 30,    // GET /generations (the table polls every 5 s while something runs)
            'pricing-check' => 30,  // POST /pricing/check
            'retry' => 10,          // POST /generations/{order}/retry
            'top-up' => 10,         // POST /balance/top-up
        ] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)->by($request->user()?->id ?: $request->ip()));
        }

        // /report password attempts: 5 per minute per IP (no user account involved).
        RateLimiter::for('report-unlock', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        //
    }
}
