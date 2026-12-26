<?php

use App\Http\Middleware\EnforcePlanModules;
use App\Http\Middleware\EnforceStaffPermissions;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use App\Support\ApiResponse;
use App\Support\DatabaseOutage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'role' => EnsureUserHasRole::class,
            'staff.permissions' => EnforceStaffPermissions::class,
        ]);

        // Security response headers on every API response (Milestone 16).
        $middleware->api(append: [
            SecurityHeaders::class,
            // Owner sections a shop's plan does not include refuse changes.
            EnforcePlanModules::class,
        ]);

        // API-only backend: never redirect an unauthenticated guest to a web
        // `login` route (there isn't one). Returning null makes Authenticate
        // throw a plain AuthenticationException, rendered as a 401 envelope.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Treat every /api/* request as JSON so an unauthenticated hit returns a
        // 401 envelope instead of trying to redirect to a (nonexistent) `login`
        // route — even when the client omits the Accept header.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Render every API exception using the standard response envelope so the
        // frontend never sees stack traces (document/phase/11, phase/12 §Error Handling).
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null; // let web routes render normally
            }

            return match (true) {
                $e instanceof ValidationException => ApiResponse::error(
                    // The reason itself, for every screen that shows only the message.
                    message: (string) (collect($e->errors())->flatten()->first() ?? 'Please check what you filled in and try again.'),
                    errors: $e->errors(),
                    status: 422,
                ),
                $e instanceof AuthenticationException => ApiResponse::error(
                    message: 'Please sign in to continue.',
                    status: 401,
                ),
                $e instanceof AuthorizationException => ApiResponse::error(
                    message: 'You are not allowed to do that.',
                    status: 403,
                ),
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => ApiResponse::error(
                    message: 'We couldn\'t find what you were looking for.',
                    status: 404,
                ),
                $e instanceof HttpExceptionInterface => ApiResponse::error(
                    message: $e->getMessage() ?: 'Request could not be completed.',
                    status: $e->getStatusCode(),
                ),
                // The database is briefly unreachable (shared MySQL restarting).
                // 503 tells the clients to keep the session and retry; a 500
                // here used to log people out when they refreshed.
                DatabaseOutage::is($e) => ApiResponse::error(
                    message: 'Listee is busy for a moment. Please try again in a few seconds.',
                    status: 503,
                )->header('Retry-After', '5'),
                default => ApiResponse::error(
                    message: config('app.debug') ? $e->getMessage() : 'Something went wrong. Please try again.',
                    status: 500,
                ),
            };
        });
    })->create();
