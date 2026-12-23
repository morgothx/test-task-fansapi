<?php

namespace App\Providers;

use App\Refresh\BrokenResponseHandler;
use App\Refresh\ResponseHandler;
use App\Upstream\HttpProfileUpstream;
use App\Upstream\ProfileUpstream;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The single seam to the outside world: a real client would replace this binding.
        $this->app->bind(ProfileUpstream::class, HttpProfileUpstream::class);

        // Handler chosen by configuration (workers read it at start: restart Horizon after a change).
        $this->app->bind(ResponseHandler::class, fn () => match (config('fansapi.handler')) {
            'broken' => new BrokenResponseHandler,
            default => throw new InvalidArgumentException('Unknown FANSAPI_HANDLER: '.config('fansapi.handler')),
        });
    }

    public function boot(): void
    {
        //
    }
}
