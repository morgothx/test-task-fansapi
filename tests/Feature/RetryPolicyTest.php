<?php

use App\Queue\AttemptDecision;
use App\Queue\FailureClass;
use App\Queue\RetryPolicy;

beforeEach(function () {
    config(['fansapi.queue.protection' => 'on']);
    fixRandomness(0.0);
});

function decide(FailureClass $class, string $reason = 'x', ?int $announced = null, int $temporary = 1, int $releases = 0, ?bool $on = null)
{
    return app(RetryPolicy::class)->decide($class, $reason, $announced, $temporary, $releases, $on ?? true);
}

it('gives up at once on a permanent failure, keeping its reason', function () {
    $decision = decide(FailureClass::Permanent, 'account_not_found');

    expect($decision->decision)->toBe(AttemptDecision::GiveUp)
        ->and($decision->reason)->toBe('account_not_found')
        ->and($decision->delaySeconds)->toBe(0);
});

it('retries a temporary failure with a delay in the upper half of the doubling step', function (int $failures, float $fraction, int $expected) {
    fixRandomness($fraction);

    $decision = decide(FailureClass::Temporary, 'http_500', temporary: $failures);

    expect($decision->decision)->toBe(AttemptDecision::Retry)->and($decision->delaySeconds)->toBe($expected);
})->with([
    'first, lowest' => [1, 0.0, 1],
    'first, highest' => [1, 1.0, 2],
    'second, lowest' => [2, 0.0, 2],
    'second, highest' => [2, 1.0, 4],
    'third, lowest' => [3, 0.0, 4],
    'third, highest' => [3, 1.0, 8],
]);

it('holds the retry delay at the configured maximum', function (float $fraction, int $expected) {
    config(['fansapi.queue.backoff_base' => 2, 'fansapi.queue.backoff_max' => 5, 'fansapi.queue.temporary_attempts' => 10]);
    fixRandomness($fraction);

    $decision = decide(FailureClass::Temporary, 'http_500', temporary: 6); // 2 * 2^5 = 64, capped to 5

    expect($decision->delaySeconds)->toBe($expected);
})->with([[0.0, 3], [1.0, 5]]);

it('gives up on the fourth temporary failure and keeps the failure reason', function () {
    $decision = decide(FailureClass::Temporary, 'http_503', temporary: 4);

    expect($decision->decision)->toBe(AttemptDecision::GiveUp)->and($decision->reason)->toBe('http_503');
});

it('follows a changed temporary budget', function () {
    config(['fansapi.queue.temporary_attempts' => 2]);

    expect(decide(FailureClass::Temporary, 'http_500', temporary: 1)->decision)->toBe(AttemptDecision::Retry)
        ->and(decide(FailureClass::Temporary, 'http_500', temporary: 2)->decision)->toBe(AttemptDecision::GiveUp);
});

it('releases a rate-limited attempt for the announced time plus a spread, never below the announced time', function (float $fraction, int $announced, int $expected) {
    fixRandomness($fraction);

    $decision = decide(FailureClass::RateLimited, 'http_429', announced: $announced);

    expect($decision->decision)->toBe(AttemptDecision::Release)
        ->and($decision->delaySeconds)->toBe($expected)
        ->and($decision->delaySeconds)->toBeGreaterThanOrEqual(min($announced, 20));
})->with([
    'no spread' => [0.0, 4, 4],
    'full spread' => [1.0, 4, 9],
    'announced zero' => [0.0, 0, 0],
    'above the cap, no spread' => [0.0, 120, 20],
    'above the cap, full spread' => [1.0, 120, 25],
]);

it('releases a rate-limited attempt without a usable header within the random range', function (float $fraction, int $expected) {
    fixRandomness($fraction);

    $decision = decide(FailureClass::RateLimited, 'http_429', announced: null);

    expect($decision->decision)->toBe(AttemptDecision::Release)->and($decision->delaySeconds)->toBe($expected);
})->with([[0.0, 3], [0.5, 6], [1.0, 8]]);

it('gives up with its own reason when the rate-limit releases are spent', function () {
    $last = decide(FailureClass::RateLimited, 'http_429', releases: 5);
    $spent = decide(FailureClass::RateLimited, 'http_429', releases: 6);

    expect($last->decision)->toBe(AttemptDecision::Release)
        ->and($spent->decision)->toBe(AttemptDecision::GiveUp)
        ->and($spent->reason)->toBe('rate_limit_exhausted');
});

it('does not let rate-limit releases and temporary failures share a budget', function () {
    expect(decide(FailureClass::Temporary, 'http_500', temporary: 1, releases: 6)->decision)->toBe(AttemptDecision::Retry)
        ->and(decide(FailureClass::RateLimited, 'http_429', temporary: 3, releases: 0)->decision)->toBe(AttemptDecision::Release);
});

it('gives up on everything when protection is off', function (FailureClass $class) {
    $decision = decide($class, 'http_500', on: false);

    expect($decision->decision)->toBe(AttemptDecision::GiveUp)->and($decision->reason)->toBe('http_500');
})->with([FailureClass::RateLimited, FailureClass::Temporary, FailureClass::Permanent]);

it('names the decisions that are stored on attempt rows', function () {
    expect(array_map(fn ($case) => $case->value, AttemptDecision::cases()))->toBe(['complete', 'retry', 'release', 'give_up', 'hold']);
});
