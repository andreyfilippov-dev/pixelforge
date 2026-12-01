<?php

use App\Http\Controllers\BalanceController;
use App\Http\Controllers\GenerationHistoryController;
use App\Http\Controllers\ImageGenerationController;
use App\Http\Controllers\PixelforgeWebhookController;
use App\Http\Controllers\PricingCheckController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\ReportController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\UseBuiltAssetsForRemoteHosts;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Inertia;

// Auth routes (login, register, logout, password reset) are registered by Laravel Fortify.
// Their Inertia pages are configured in App\Providers\FortifyServiceProvider.

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
})->name('home');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', fn () => Inertia::render('Dashboard'))->name('dashboard');

    Route::get('/generate', [ImageGenerationController::class, 'create'])->name('generate.create');
    Route::post('/generate', [ImageGenerationController::class, 'store'])
        ->middleware('throttle:generate')
        ->name('generate.store');

    Route::get('/generations', GenerationHistoryController::class)
        ->middleware('throttle:generations')
        ->name('generations.index');

    Route::post('/generations/{order}/retry', [ImageGenerationController::class, 'retry'])
        ->middleware('throttle:retry')
        ->name('generations.retry');

    Route::get('/pricing', PricingController::class)->name('pricing');
    Route::post('/pricing/check', PricingCheckController::class)
        ->middleware('throttle:pricing-check')
        ->name('pricing.check');

    Route::post('/balance/top-up', [BalanceController::class, 'topUp'])
        ->middleware('throttle:top-up')
        ->name('balance.top-up');
});

// Revenue/cost report, protected by REPORT_PASSWORD (not by user accounts).
Route::get('/report', [ReportController::class, 'show'])->name('report');
Route::post('/report/unlock', [ReportController::class, 'unlock'])->middleware('throttle:report-unlock')->name('report.unlock');
Route::post('/report/lock', [ReportController::class, 'lock'])->name('report.lock');

// Pixelforge webhooks (https://pixelforge.promptedit.dev/docs#webhooks), authenticated by their signature.
// Called by Pixelforge's servers, not browsers: no session, cookies, CSRF or Inertia.
Route::withoutMiddleware([
    StartSession::class,
    ShareErrorsFromSession::class,
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    PreventRequestForgery::class,
    HandleInertiaRequests::class,
    UseBuiltAssetsForRemoteHosts::class,
])->group(function () {
    Route::post('/webhooks/pixelforge', PixelforgeWebhookController::class)->name('webhooks.pixelforge');
});
