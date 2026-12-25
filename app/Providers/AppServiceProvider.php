<?php

namespace App\Providers;

use App\Queue\Randomness;
use App\Queue\SystemRandomness;
use App\Refresh\BrokenResponseHandler;
use App\Refresh\ResponseHandler;
use App\Refresh\SafeResponseHandler;
use App\Upstream\HttpProfileUpstream;
use App\Upstream\ProfileUpstream;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Delays draw their jitter from here; tests replace it with a fixed value.
        $this->app->bind(Randomness::class, SystemRandomness::class);

        // The single seam to the outside world: a real client would replace this binding.
        $this->app->bind(ProfileUpstream::class, HttpProfileUpstream::class);

        // Handler chosen by configuration (workers read it at start: restart Horizon after a change).
        $this->app->bind(ResponseHandler::class, fn () => match (config('fansapi.handler')) {
            'safe' => $this->app->make(SafeResponseHandler::class),
            'broken' => config('fansapi.fake_upstream.enabled')
                ? new BrokenResponseHandler
                : throw new InvalidArgumentException('FANSAPI_HANDLER=broken is the incident and runs only with the simulated upstream: set FANSAPI_FAKE_UPSTREAM=true, or use "safe".'),
            default => throw new InvalidArgumentException(
                'Unknown FANSAPI_HANDLER "'.config('fansapi.handler').'": use "safe" or "broken".'
            ),
        });
    }

    public function boot(): void
    {
        // A relation loaded inside a loop is an N+1 waiting for data: fail loudly while developing and testing.
        Model::preventLazyLoading(! $this->app->isProduction());
    }
}
