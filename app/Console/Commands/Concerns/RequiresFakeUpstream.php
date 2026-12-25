<?php

namespace App\Console\Commands\Concerns;

/**
 * For the commands that rewrite profiles or the simulated upstream's state. They ship in the production image,
 * so each one refuses to run unless the simulator is switched on (FANSAPI_FAKE_UPSTREAM), which production never does.
 */
trait RequiresFakeUpstream
{
    /** Prints why and returns true when the simulator is off: the caller returns FAILURE before touching anything. */
    protected function fakeUpstreamIsOff(): bool
    {
        if (config('fansapi.fake_upstream.enabled')) {
            return false;
        }

        $this->error("{$this->getName()} changes data and the simulated upstream's state: set FANSAPI_FAKE_UPSTREAM=true to run it (never in production).");

        return true;
    }
}
