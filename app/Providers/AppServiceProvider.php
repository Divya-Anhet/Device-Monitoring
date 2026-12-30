<?php

namespace App\Providers;

use App\Services\Emm\EmmProvider;
use App\Services\Emm\ManageEngineProvider;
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
        $this->app->bind(EmmProvider::class, ManageEngineProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction() || env('FORCE_HTTPS', false)) {
            URL::forceScheme('https');
        }

        RateLimiter::for('android-apk-upload', fn (Request $request) => Limit::perMinute(10)
            ->by($request->route()->getName().'|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('screen-frames', function (Request $request) {
            $token = $request->bearerToken();

            return [
                Limit::perMinute(2000)->by('source:'.$request->ip()),
                Limit::perMinute(130)->by($token ? 'device:'.hash('sha256', $token) : 'anonymous:'.$request->ip()),
            ];
        });
    }
}
