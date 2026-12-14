<?php

namespace App\Providers;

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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('company-scan', fn (Request $request): Limit => $this->scanLimit($request, 10));
        RateLimiter::for('competitor-scan', fn (Request $request): Limit => $this->scanLimit($request, 5));
    }

    /**
     * Only a submitted website starts a crawl, so opening or revisiting the empty page is not counted.
     */
    private function scanLimit(Request $request, int $perMinute): Limit
    {
        if (! $request->query->has('website')) {
            return Limit::none();
        }

        return Limit::perMinute($perMinute)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
    }
}
