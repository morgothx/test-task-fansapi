<?php

use App\Http\Controllers\FakeUpstreamController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ProfileController;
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
// The names become a Redis key and a fixture path, so only the shapes of real ones are routed: no dots, no slashes.
Route::get('/fake-upstream/{account}/{username}', FakeUpstreamController::class)
    ->where(['account' => '[A-Za-z0-9_-]{1,64}', 'username' => '[A-Za-z0-9_]{1,64}'])
    ->withoutMiddleware($bare);
// A read-only view of the stored data; 404 unless the simulated upstream is on. No session, no cookies.
Route::get('/profiles', [ProfileController::class, 'index'])->withoutMiddleware($bare);
Route::get('/profiles/{profile}', [ProfileController::class, 'show'])->whereNumber('profile')->withoutMiddleware($bare);
