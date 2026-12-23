<?php

namespace App\Refresh;

use App\Models\Profile;
use App\Upstream\UpstreamResponse;

/** Turns an upstream response into stored profile data. Spec 3 adds the correct implementation. */
interface ResponseHandler
{
    public function handle(Profile $profile, UpstreamResponse $response): void;
}
