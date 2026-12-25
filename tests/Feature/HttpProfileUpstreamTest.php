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

it('returns a body within the size limit whole and not truncated', function () {
    config(['fansapi.max_response_bytes' => 100]);
    Http::fake(['*' => Http::response(str_repeat('a', 100), 200)]);

    $response = (new HttpProfileUpstream)->fetch('acct_a', 'madison420ivy');

    expect($response->body)->toBe(str_repeat('a', 100))->and($response->truncated)->toBeFalse();
});

it('flags a body over the size limit as truncated and keeps none of it', function () {
    config(['fansapi.max_response_bytes' => 100]);
    Http::fake(['*' => Http::response(str_repeat('a', 5000), 200)]);

    $response = (new HttpProfileUpstream)->fetch('acct_a', 'madison420ivy');

    expect($response->body)->toBe('')->and($response->truncated)->toBeTrue();
});

it('rejects on a declared length over the limit without reading the body', function () {
    config(['fansapi.max_response_bytes' => 100]);
    Http::fake(['*' => Http::response('{"likes":1,"revision":1}', 200, ['Content-Length' => '5000'])]);

    $response = (new HttpProfileUpstream)->fetch('acct_a', 'madison420ivy');

    expect($response->body)->toBe('')->and($response->truncated)->toBeTrue();
});

it('does not follow redirects: a 302 comes back as a plain response and the client is told not to follow', function () {
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent = $options;

        return Http::response('', 302, ['Location' => 'http://internal.test/admin']);
    });

    $response = (new HttpProfileUpstream)->fetch('acct_a', 'madison420ivy');

    // Http::fake never redirects, so this checks the option the real client receives, not Guzzle's behaviour.
    expect($sent['allow_redirects'])->toBeFalse()
        ->and($response->status)->toBe(302);
});
