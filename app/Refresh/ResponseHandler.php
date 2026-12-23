<?php

namespace App\Refresh;

use App\Models\Profile;
use App\Upstream\UpstreamResponse;

/** Turns an upstream response into stored profile data and reports what it did. */
interface ResponseHandler
{
    public function handle(Profile $profile, UpstreamResponse $response): RefreshResult;
}
