<?php

namespace App\Upstream;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Real HTTP call to the simulated upstream. The Laravel HTTP client does not throw on
 * 4xx/5xx (only on timeouts / connection errors), so 429, 500 and 404 come back as ordinary responses.
 */
class HttpProfileUpstream implements ProfileUpstream
{
    public function fetch(string $account, string $username): UpstreamResponse
    {
        try {
            $response = Http::baseUrl(config('fansapi.upstream.base_url'))
                ->timeout(config('fansapi.upstream.http_timeout'))
                ->connectTimeout(config('fansapi.upstream.connect_timeout'))
                ->acceptJson()
                ->get('/fake-upstream/'.rawurlencode($account).'/'.rawurlencode($username));
        } catch (ConnectionException $e) {
            throw new NoUpstreamResponse('No response from upstream', 0, $e);
        }

        $headers = [];
        foreach ($response->headers() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        return new UpstreamResponse($response->status(), $headers, $response->body());
    }
}
