<?php

namespace App\Upstream;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Real HTTP call to the simulated upstream. The Laravel HTTP client does not throw on
 * 4xx/5xx (only on timeouts / connection errors), so 429, 500 and 404 come back as ordinary responses.
 */
class HttpProfileUpstream implements ProfileUpstream
{
    public function fetch(string $account, string $username): UpstreamResponse
    {
        $limit = (int) config('fansapi.max_response_bytes');
        $sink = new CappedBodyStream(Utils::streamFor(fopen('php://temp', 'w+')), $limit);
        $received = null;

        try {
            $response = Http::baseUrl(config('fansapi.upstream.base_url'))
                ->timeout(config('fansapi.upstream.http_timeout'))
                ->connectTimeout(config('fansapi.upstream.connect_timeout'))
                ->acceptJson()
                // A profile API has no reason to redirect: following a 302 could send the request to another host.
                ->withoutRedirecting()
                ->withOptions([
                    // The body goes into a sink that refuses more than $limit bytes (cURL then aborts the transfer).
                    'sink' => $sink,
                    // Headers arrive before the body: remember them, and refuse a declared length over the limit.
                    'on_headers' => function (ResponseInterface $headersOnly) use ($sink, $limit, &$received): void {
                        $received = $headersOnly;
                        if ((int) $headersOnly->getHeaderLine('Content-Length') > $limit) {
                            $sink->refuseBody();
                        }
                    },
                ])
                ->get('/fake-upstream/'.rawurlencode($account).'/'.rawurlencode($username));
        } catch (ConnectionException|GuzzleException $e) {
            if ($sink->exceeded && $received !== null) {
                // Aborted by the size cap, not by the network: the status and headers are real, the body is not stored.
                return new UpstreamResponse($received->getStatusCode(), $this->headersOf($received), '', true);
            }

            throw new NoUpstreamResponse('No response from upstream', 0, $e);
        }

        $headers = $this->headersOf($response->toPsrResponse());
        $body = $response->body();

        // Fakes and other transports ignore the sink: apply the same cap to what was handed over.
        if (strlen($body) > $limit || (int) ($headers['content-length'] ?? 0) > $limit) {
            return new UpstreamResponse($response->status(), $headers, '', true);
        }

        return new UpstreamResponse($response->status(), $headers, $body);
    }

    /** @return array<string, string> */
    private function headersOf(ResponseInterface $response): array
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        return $headers;
    }
}
