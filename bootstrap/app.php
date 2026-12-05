<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Mailgun posts the inbound route without a session token. The
        // controller checks Mailgun's HMAC instead.
        $middleware->validateCsrfTokens(except: [
            'webhooks/mailgun/inbound',
        ]);

        $middleware->alias([
            'abilities' => CheckAbilities::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            return response()
                ->json(['message' => 'Too Many Requests.'], 429)
                ->withHeaders($exception->getHeaders());
        });

        $exceptions->render(function (AccessDeniedHttpException $exception, Request $request) {
            if (! $request->is('api/*') || ! $exception->getPrevious() instanceof MissingAbilityException) {
                return null;
            }

            return response()->json([
                'message' => 'This token does not have the required ability.',
            ], 403);
        });

        $exceptions->render(function (MethodNotAllowedHttpException $exception, Request $request) {
            if (! $request->is('api/v1/sales') && ! $request->is('api/v1/sales/*')) {
                return null;
            }

            return response()->json([
                'message' => 'Sales are read-only.',
            ], 405);
        });
    })->create();
