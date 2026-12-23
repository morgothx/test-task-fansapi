<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioResponder;
use App\FakeUpstream\ScenarioStore;

beforeEach(function () {
    $this->store = app(ScenarioStore::class);
    $this->store->reset();
});

function answer(string $account = 'acct_burst', string $username = 'workload_burst_01')
{
    return app(ScenarioResponder::class)->respond($account, $username);
}

it('announces how long to wait in the retry-after scenario, and does not in the plain one', function () {
    config(['fansapi.fake_upstream.retry_after_seconds' => 4]);
    $this->store->set('acct_burst', Scenario::RateLimitedRetryAfter);
    $this->store->set('acct_plain', Scenario::RateLimited);

    $with = answer('acct_burst');
    $without = answer('acct_plain');

    expect($with->status)->toBe(429)
        ->and($with->headers['Retry-After'])->toBe('4')
        ->and($with->headers['x-rate-limit-remaining-minute'])->toBe('0')
        ->and(json_decode($with->body, true))->toBe(['error' => 'Too Many Requests'])
        ->and($without->status)->toBe(429)
        ->and($without->headers)->not->toHaveKey('Retry-After');
});

it('serves the baseline fixture to workload profiles and still refuses unknown names', function () {
    $this->store->set('acct_ok', Scenario::NewFormat);

    $body = json_decode(answer('acct_ok', 'workload_ok_07')->body, true);

    expect($body['profile']['likes'])->toBe(121000)
        ->and($body['revision'])->toBe(11)
        ->and(answer('acct_ok', 'nobody')->status)->toBe(404);
});

it('delays only rate-limited responses and only when a delay is configured', function () {
    $this->store->set('acct_burst', Scenario::RateLimitedRetryAfter);
    $this->store->set('acct_ok', Scenario::NewFormat);

    config(['fansapi.fake_upstream.throttle_delay_ms' => 0]);
    $start = microtime(true);
    answer('acct_burst');
    $withoutDelay = microtime(true) - $start;

    config(['fansapi.fake_upstream.throttle_delay_ms' => 60]);
    $start = microtime(true);
    answer('acct_burst');
    $throttled = microtime(true) - $start;

    $start = microtime(true);
    answer('acct_ok', 'workload_ok_01');
    $healthy = microtime(true) - $start;

    expect($withoutDelay)->toBeLessThan(0.05)
        ->and($throttled)->toBeGreaterThanOrEqual(0.06)
        ->and($healthy)->toBeLessThan(0.05);
});

it('counts responses per account and status, and clears the counters', function () {
    $this->store->set('acct_burst', Scenario::RateLimitedRetryAfter);
    $this->store->set('acct_ok', Scenario::NewFormat);

    answer('acct_burst');
    answer('acct_burst');
    answer('acct_ok', 'workload_ok_01');

    expect($this->store->responseCounts('acct_burst'))->toBe([429 => 2])
        ->and($this->store->responseCounts('acct_ok'))->toBe([200 => 1])
        ->and($this->store->responseCounts('acct_unknown'))->toBe([]);

    $this->store->reset();

    expect($this->store->responseCounts('acct_burst'))->toBe([]);
});
