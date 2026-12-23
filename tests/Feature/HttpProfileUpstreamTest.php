<?php

use App\Upstream\HttpProfileUpstream;
use App\Upstream\NoUpstreamResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

it('returns 4xx and 5xx as ordinary responses, not exceptions', function (int $status, string $body) {
    Http::fake(['*' => Http::response($body, $status, ['X-Rate-Limit-Remaining-Minute' => '0'])]);

    $response = (new HttpProfileUpstream)->fetch('acct_a', 'madison420ivy');

    expect($response->status)->toBe($status)
        ->and($response->body)->toBe($body)
        ->and($response->header('x-rate-limit-remaining-minute'))->toBe('0');
})->with([
    '429' => [429, '{"error":"Too Many Requests"}'],
    '500 empty' => [500, ''],
    '404' => [404, '{"error":"Not Found","code":"account_not_found"}'],
]);

it('calls the configured simulated upstream and nothing else', function () {
    config(['fansapi.upstream.base_url' => 'http://fake-upstream.test']);
    Http::fake(['*' => Http::response('{}', 200)]);

    (new HttpProfileUpstream)->fetch('acct_a', 'madison420ivy');

    Http::assertSent(fn ($request) => $request->url() === 'http://fake-upstream.test/fake-upstream/acct_a/madison420ivy');
});

it('reports no response when the connection times out', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    expect(fn () => (new HttpProfileUpstream)->fetch('acct_a', 'madison420ivy'))
        ->toThrow(NoUpstreamResponse::class);
});
