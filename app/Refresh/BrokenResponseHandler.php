<?php

namespace App\Refresh;

use App\Models\Profile;
use App\Upstream\UpstreamResponse;

/**
 * THE INCIDENT, ON PURPOSE. Do not "improve" this class: the before/after comparison needs it as is.
 *
 *  - reads `likes` from the top level only (the new format nests it under `profile`)
 *  - defaults a missing value to 0
 *  - stores the top-level revision as received, never compared with the stored one
 *  - ignores the HTTP status and marks EVERY response as a successful refresh
 */
class BrokenResponseHandler implements ResponseHandler
{
    public function handle(Profile $profile, UpstreamResponse $response): RefreshResult
    {
        $data = json_decode($response->body, true);
        $data = is_array($data) ? $data : [];

        $profile->likes = $data['likes'] ?? 0;
        if (array_key_exists('revision', $data)) {
            $profile->revision = $data['revision'];
        }
        $profile->last_success_at = now();
        $profile->save();

        return RefreshResult::markedSuccess();
    }
}
