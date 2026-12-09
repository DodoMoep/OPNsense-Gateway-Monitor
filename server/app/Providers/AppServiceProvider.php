<?php

namespace App\Providers;

use App\Http\Controllers\Web\SystemController;
use App\Ingestion\GatewayResolver;
use App\Models\Setting;
use App\Models\User;
use App\Services\EventRecorder;
use App\Support\Roles;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per request / per job state.
        $this->app->scoped(GatewayResolver::class);
        $this->app->scoped(EventRecorder::class);
    }

    public function boot(): void
    {
        if (config('app.env') === 'production' && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers());

        // Settings changed in the UI override config defaults (only whitelisted keys).
        try {
            if (! $this->app->runningUnitTests() && Schema::hasTable('settings')) {
                foreach (array_keys(SystemController::EDITABLE) as $key) {
                    $value = Setting::read($key);
                    if ($value !== null) {
                        config([$key => $value]);
                    }
                }
            }
        } catch (Throwable) {
            // Database not reachable yet (e.g. during image build or first start).
        }

        // Super administrators pass all permission checks; tenant isolation is still applied
        // by query scopes (they are unrestricted there as well).
        Gate::before(fn (User $user) => $user->hasRole(Roles::SUPER_ADMIN) ? true : null);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('collector', fn (Request $request) => Limit::perMinute(600)->by($request->bearerToken() ? hash('sha256', $request->bearerToken()) : $request->ip()));
        RateLimiter::for('collector-register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
    }
}
