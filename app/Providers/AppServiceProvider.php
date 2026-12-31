<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Services\PlanAccessService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One plan-access picture per request (it is read many times while
        // building a shop page or pricing an order).
        $this->app->scoped(PlanAccessService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Baseline API rate limit (Milestone 16 §Rate Limiting): 120 req/min per
        // authenticated user, else per IP. Disabled under tests so the suite,
        // which shares one IP, isn't throttled.
        RateLimiter::for('api', function (Request $request) {
            if (app()->environment('testing')) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        // A sign-in left unused too long stops working (config sanctum.idle_days),
        // so a lost phone or a copied token does not open an account for ever.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }
            $role = $token->tokenable?->role;
            $days = (int) config('sanctum.idle_days.'.($role instanceof UserRole ? $role->value : ''), 0);

            return $days <= 0 || ($token->last_used_at ?? $token->created_at)->gt(now()->subDays($days));
        });

        // The plan-access picture belongs to one request; a long-lived worker
        // (or the test client) must not carry it into the next.
        // Only that one: work put off until after the answer (defer) waits in
        // another such instance, and would be lost with it.
        Event::listen(
            RequestHandled::class,
            fn () => $this->app->forgetInstance(PlanAccessService::class),
        );
    }
}
