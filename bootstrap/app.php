<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\UseBuiltAssetsForRemoteHosts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The app always runs behind nginx (and optionally a tunnel such as ngrok): trust X-Forwarded-*
        // so URLs, redirects and secure cookies use the public https scheme and host.
        $middleware->trustProxies(at: '*');

        $middleware->web(prepend: [
            UseBuiltAssetsForRemoteHosts::class,
        ], append: [
            HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Our own rate limits (throttle middleware): never the bare "429 Too Many Requests" page, which Inertia
        // would show full screen. Inertia requests get a "throttle" form error (shown in a popup); JSON requests
        // a JSON error. Both keep the Retry-After header.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            $seconds = (int) ($e->getHeaders()['Retry-After'] ?? 60);
            $message = "Too many requests. Please wait {$seconds} ".($seconds === 1 ? 'second' : 'seconds').' and try again.';

            if ($request->header('X-Inertia')) {
                return back()->withErrors(['throttle' => $message])->withHeaders($e->getHeaders());
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'error' => ['code' => 'too_many_requests', 'message' => $message]], 429, $e->getHeaders());
            }

            return null; // default rendering
        });
    })->create()
    // Env file by domain: production reads .env.prod; everything else (localhost, *.local, tunnels, tests,
    // artisan) reads .env.local, which is shared with docker compose. Real env vars still take precedence.
    // Never upload .env.local to the server: a request with another Host header would load it.
    ->loadEnvironmentFrom(match (strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0])) {
        'andreyfilippov.freehosting.dev' => '.env.prod',
        default => '.env.local',
    });
