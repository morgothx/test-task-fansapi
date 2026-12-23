<?php

use App\Queue\AccountThrottle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    Carbon::setTestNow('2026-12-23 10:00:00');
    $this->logs = captureLogs();
    $this->throttle = app(AccountThrottle::class);
});
afterEach(fn () => Carbon::setTestNow());

function logged(object $test, string $message): array
{
    return collect($test->logs->getRecords())->filter(fn ($r) => $r->message === $message)->map(fn ($r) => $r->context)->values()->all();
}

it('is not cooling until a rate limit starts it', function () {
    expect($this->throttle->remainingSeconds('acct_a'))->toBe(0);
});

it('cools one account without touching another', function () {
    $this->throttle->startCooling('acct_a', 10);

    expect($this->throttle->remainingSeconds('acct_a'))->toBe(10)
        ->and($this->throttle->remainingSeconds('acct_b'))->toBe(0);
});

it('counts the cooling down and rounds up the part of a second', function () {
    $this->throttle->startCooling('acct_a', 10);
    Carbon::setTestNow(now()->addMilliseconds(3500));

    expect($this->throttle->remainingSeconds('acct_a'))->toBe(7);
});

it('extends a cooling and never shortens it', function () {
    $this->throttle->startCooling('acct_a', 10);
    $this->throttle->startCooling('acct_a', 4);
    expect($this->throttle->remainingSeconds('acct_a'))->toBe(10);

    $this->throttle->startCooling('acct_a', 30);
    expect($this->throttle->remainingSeconds('acct_a'))->toBe(30);
});

it('stops cooling on its own and logs the end once, by the first caller after it', function () {
    $this->throttle->startCooling('acct_a', 10);
    Carbon::setTestNow(now()->addSeconds(11));

    expect($this->throttle->remainingSeconds('acct_a'))->toBe(0)
        ->and($this->throttle->remainingSeconds('acct_a'))->toBe(0)
        ->and(logged($this, 'account cooling ended'))->toBe([['account' => 'acct_a']]);
});

it('does not log an end for an account that never cooled', function () {
    $this->throttle->remainingSeconds('acct_a');

    expect(logged($this, 'account cooling ended'))->toBe([]);
});

it('logs the start with the account and the length only', function () {
    $this->throttle->startCooling('acct_a', 12);

    expect(logged($this, 'account cooling started'))->toBe([['account' => 'acct_a', 'seconds' => 12]]);
});

it('starts a new cooling after an earlier one ended', function () {
    $this->throttle->startCooling('acct_a', 5);
    Carbon::setTestNow(now()->addSeconds(20));
    $this->throttle->remainingSeconds('acct_a');

    $this->throttle->startCooling('acct_a', 8);

    expect($this->throttle->remainingSeconds('acct_a'))->toBe(8);
});
