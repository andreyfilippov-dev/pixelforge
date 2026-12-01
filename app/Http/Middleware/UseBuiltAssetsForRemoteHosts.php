<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Vite dev server (HMR) runs on this machine at http://localhost:5173, so only browsers on this machine
 * can load assets from it. When the app is opened through any other host — e.g. an ngrok/Expose tunnel —
 * serve the built assets from public/build instead (same origin, works over https).
 *
 * Run `make assets` (or `npm run build`) to (re)build them.
 */
class UseBuiltAssetsForRemoteHosts
{
    public function handle(Request $request, Closure $next): Response
    {
        // Production always uses the build: a public/hot file uploaded by mistake must not point pages at Vite.
        if (app()->isProduction() || ! $this->canReachDevServer($request->getHost())) {
            // Point Laravel at a hot file that never exists, so @vite uses the build manifest.
            Vite::useHotFile(storage_path('framework/vite.hot.disabled'));
        }

        return $next($request);
    }

    private function canReachDevServer(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]', parse_url((string) config('app.url'), PHP_URL_HOST)], true)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }
}
