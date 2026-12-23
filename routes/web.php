<?php

use App\Http\Controllers\FakeUpstreamController;
use App\Http\Controllers\HealthController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
// Probes and the simulated upstream must not start sessions or set cookies.
$bare = [
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
];

Route::get('/health', HealthController::class)->withoutMiddleware($bare);
Route::get('/fake-upstream/{account}/{username}', FakeUpstreamController::class)->withoutMiddleware($bare);
