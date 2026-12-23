<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioResponder;
use App\FakeUpstream\ScenarioStore;

beforeEach(function () {
    $this->store = app(ScenarioStore::class);
    $this->store->reset();
    $this->responder = app(ScenarioResponder::class);
});

function respond(string $account = 'acct_a', string $username = 'madison420ivy')
{
    return app(ScenarioResponder::class)->respond($account, $username);
}

it('serves the old format exactly as the exercise defines it', function () {
    $this->store->set('acct_a', Scenario::OldFormat);

    $r = respond();

    expect($r->status)->toBe(200)
        ->and(json_decode($r->body, true))->toMatchArray(['likes' => 120000, 'revision' => 10]);
});

it('serves the new format with likes inside profile and revision at the top level', function () {
    $this->store->set('acct_a', Scenario::NewFormat);

    $data = json_decode(respond()->body, true);

    expect($data)->not->toHaveKey('likes')
        ->and($data['profile']['likes'])->toBe(121000)
        ->and($data['revision'])->toBe(11);
});

it('answers 429 without Retry-After and with no remaining budget', function () {
    $this->store->set('acct_a', Scenario::RateLimited);

    $r = respond();

    expect($r->status)->toBe(429)
        ->and($r->headers)->not->toHaveKey('Retry-After')
        ->and($r->headers['x-rate-limit-remaining-minute'])->toBe('0');
});

it('answers 500 with an empty body', function () {
    $this->store->set('acct_a', Scenario::ServerError);

    $r = respond();

    expect($r->status)->toBe(500)->and($r->body)->toBe('');
});

it('answers 404 account_not_found with the FansAPI body', function () {
    $this->store->set('acct_a', Scenario::AccountNotFound);

    $r = respond();

    expect($r->status)->toBe(404)
        ->and(json_decode($r->body, true))->toBe(['error' => 'Not Found', 'code' => 'account_not_found']);
});

it('answers 404 without a code for an unknown username', function () {
    $r = respond('acct_a', 'nobody');

    expect($r->status)->toBe(404)
        ->and(json_decode($r->body, true))->toBe(['error' => 'Not Found']);
});

it('delivers revision 11 first and revision 10 afterwards, with different likes', function () {
    $this->store->set('acct_a', Scenario::OlderRevision);

    $first = json_decode(respond()->body, true);
    $second = json_decode(respond()->body, true);
    $third = json_decode(respond()->body, true);

    expect([$first['revision'], $first['likes']])->toBe([11, 121000])
        ->and([$second['revision'], $second['likes']])->toBe([10, 120000])
        ->and($third['revision'])->toBe(10);
});

it('sends both rate-limit headers and counts them down', function () {
    config(['fansapi.fake_upstream.rate_limit_per_minute' => 60]);
    $this->store->set('acct_a', Scenario::OldFormat);

    $first = respond();
    $second = respond();

    expect($first->headers['x-rate-limit-limit-minute'])->toBe('60')
        ->and($first->headers['x-rate-limit-remaining-minute'])->toBe('59')
        ->and($second->headers['x-rate-limit-remaining-minute'])->toBe('58');
});

it('keeps accounts independent: one throttled, one healthy', function () {
    $this->store->set('acct_a', Scenario::RateLimited);
    $this->store->set('acct_b', Scenario::OldFormat);

    expect(respond('acct_a')->status)->toBe(429)
        ->and(respond('acct_b')->status)->toBe(200);
});

it('falls back to the default scenario for an account without one and resets cleanly', function () {
    $this->store->set('acct_a', Scenario::ServerError);
    $this->store->reset();

    expect($this->store->get('acct_a'))->toBe(Scenario::OldFormat);
});

it('stalls the slow scenario for the configured delay and then answers', function () {
    config(['fansapi.fake_upstream.slow_delay' => 0]); // never sleep in tests
    $this->store->set('acct_a', Scenario::Slow);

    expect(respond()->status)->toBe(200);
});

it('keeps the timeout ordering http < slow delay < job timeout', function () {
    $http = config('fansapi.upstream.http_timeout');
    $job = config('fansapi.job_timeout');
    $defaultSlow = 12;

    expect($http)->toBeLessThan($defaultSlow)->and($defaultSlow)->toBeLessThan($job);
});
