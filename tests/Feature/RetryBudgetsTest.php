<?php

use App\Jobs\RefreshProfileJob;
use App\Queue\RetryBudgets;

it('derives the longest pending time from the budgets of the default settings', function () {
    // 4 temporary * max(30 backoff + 5 http, 90 redelivery) + 6 rate limit * (20 cap + 5 spread + 5 http) + 120 margin
    expect(app(RetryBudgets::class)->maxPendingSeconds())->toBe(4 * 90 + 6 * 30 + 120)
        ->and(app(RetryBudgets::class)->maxPendingSeconds())->toBe(660)
        ->and(app(RetryBudgets::class)->uniqueSeconds())->toBe(720);
});

it('recomputes the pending time when a budget changes', function (string $key, int|float $value, int $expected) {
    config([$key => $value]);

    expect(app(RetryBudgets::class)->maxPendingSeconds())->toBe($expected);
})->with([
    'more temporary attempts' => ['fansapi.queue.temporary_attempts', 6, 6 * 90 + 6 * 30 + 120],
    'more rate-limit releases' => ['fansapi.queue.rate_limit_releases', 10, 4 * 90 + 10 * 30 + 120],
    'longer announced delays' => ['fansapi.queue.retry_after_cap', 60, 4 * 90 + 6 * 70 + 120],
    'shorter redelivery time, backoff dominates' => ['queue.connections.redis.retry_after', 10, 4 * 35 + 6 * 30 + 120],
    'larger margin' => ['fansapi.queue.pending_margin', 300, 4 * 90 + 6 * 30 + 300],
]);

it('gives the refresh job a unique-lock lifetime longer than its longest pending time', function () {
    $job = new RefreshProfileJob(1);

    expect($job->uniqueFor())->toBe(app(RetryBudgets::class)->uniqueSeconds())
        ->and($job->uniqueFor())->toBeGreaterThan(app(RetryBudgets::class)->maxPendingSeconds())
        ->and($job->uniqueFor())->toBeGreaterThan($job->timeout);
});
