<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Queue\AccountThrottle;
use App\Queue\HoldWhileAccountCooling;
use App\Queue\LimitAccountConcurrency;
use App\Queue\RunOneAttemptPerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\Support\FakeDelivery;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.queue.protection' => 'on']);
    Redis::flushdb();
    Cache::flush();
    Carbon::setTestNow('2026-12-23 10:00:00');
    fixRandomness(0.0);
    $this->profile = Profile::factory()->create(['account' => 'acct_a']);
    $this->delivery = new FakeDelivery('job-1', 1);
    $this->job = (new RefreshProfileJob($this->profile->id))->setJob($this->delivery);
    $this->ran = false;
    $this->next = function () {
        $this->ran = true;
    };
});
afterEach(fn () => Carbon::setTestNow());

it('lists the three hold middleware in order when protection is on, and none when it is off', function () {
    $on = (new RefreshProfileJob($this->profile->id))->middleware();
    config(['fansapi.queue.protection' => 'off']);
    $off = (new RefreshProfileJob($this->profile->id))->middleware();

    expect(array_map('get_class', $on))->toBe([HoldWhileAccountCooling::class, RunOneAttemptPerProfile::class, LimitAccountConcurrency::class])
        ->and($off)->toBe([]);
});

/* ---------- cooling ---------- */

it('releases a job of a cooling account for the rest of the cooling plus a spread, without running it', function (float $fraction, int $expected) {
    fixRandomness($fraction);
    app(AccountThrottle::class)->startCooling('acct_a', 10);

    app(HoldWhileAccountCooling::class)->handle($this->job, $this->next);

    $row = $this->profile->attempts()->sole();
    expect($this->ran)->toBeFalse()
        ->and($this->delivery->isReleased())->toBeTrue()
        ->and($this->delivery->releaseDelay)->toBe($expected)
        ->and([$row->outcome, $row->held_reason, $row->decision, $row->delay_ms])->toBe(['held', 'account_cooling', 'hold', $expected * 1000]);
})->with([
    'lowest spread' => [0.0, 10],
    'full spread (5 s)' => [1.0, 15],
]);

it('lets a job of a healthy account through', function () {
    app(AccountThrottle::class)->startCooling('acct_other', 10);

    app(HoldWhileAccountCooling::class)->handle($this->job, $this->next);

    expect($this->ran)->toBeTrue()->and($this->delivery->isReleased())->toBeFalse()->and($this->profile->attempts()->count())->toBe(0);
});

it('spreads the return of held jobs after the cooling ends, not all at the same second', function () {
    app(AccountThrottle::class)->startCooling('acct_a', 10);
    $delays = collect([0.0, 0.5, 1.0])->map(function (float $fraction) {
        fixRandomness($fraction);
        $delivery = new FakeDelivery('job-'.$fraction, 1);
        app(HoldWhileAccountCooling::class)->handle((new RefreshProfileJob($this->profile->id))->setJob($delivery), $this->next);

        return $delivery->releaseDelay;
    });

    expect($delays->all())->toBe([10, 13, 15])->and($delays->unique())->toHaveCount(3);
});

/* ---------- one attempt per profile ---------- */

it('runs the job while holding the run lock and frees it afterwards', function () {
    $during = null;
    app(RunOneAttemptPerProfile::class)->handle($this->job, function () use (&$during) {
        $during = Cache::lock('fansapi:profile-run:'.$this->profile->id, 1)->get();
    });

    expect($during)->toBeFalse()
        ->and(Cache::lock('fansapi:profile-run:'.$this->profile->id, 1)->get())->toBeTrue();
});

it('frees the run lock when the job throws', function () {
    expect(fn () => app(RunOneAttemptPerProfile::class)->handle($this->job, fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class);

    expect(Cache::lock('fansapi:profile-run:'.$this->profile->id, 1)->get())->toBeTrue();
});

it('holds a second attempt of a profile that is running, for a random 2 to 5 seconds', function (float $fraction, int $expected) {
    fixRandomness($fraction);
    Cache::lock('fansapi:profile-run:'.$this->profile->id, 60)->get();

    app(RunOneAttemptPerProfile::class)->handle($this->job, $this->next);

    $row = $this->profile->attempts()->sole();
    expect($this->ran)->toBeFalse()
        ->and($this->delivery->releaseDelay)->toBe($expected)
        ->and([$row->outcome, $row->held_reason])->toBe(['held', 'profile_busy']);
})->with([[0.0, 2], [1.0, 5]]);

it('does not free the run lock of another holder', function () {
    $lock = Cache::lock('fansapi:profile-run:'.$this->profile->id, 60);
    $lock->get();

    app(RunOneAttemptPerProfile::class)->handle($this->job, $this->next);

    expect(Cache::lock('fansapi:profile-run:'.$this->profile->id, 1)->get())->toBeFalse();
});

it('keeps the run lock longer than the job timeout and shorter than the redelivery time', function () {
    expect(config('fansapi.queue.slot_seconds'))->toBeGreaterThan(config('fansapi.job_timeout'))
        ->and(config('fansapi.queue.slot_seconds'))->toBeLessThan(config('queue.connections.redis.retry_after'));
});

/* ---------- account concurrency ---------- */

it('runs a job when the account has a free slot and frees the slot afterwards', function () {
    config(['fansapi.queue.account_limit' => 1]);

    app(LimitAccountConcurrency::class)->handle($this->job, $this->next);
    $again = new FakeDelivery('job-2', 1);
    $this->ran = false;
    app(LimitAccountConcurrency::class)->handle((new RefreshProfileJob($this->profile->id))->setJob($again), $this->next);

    expect($this->ran)->toBeTrue()->and($again->isReleased())->toBeFalse();
});

it('holds a job when the account is at its limit, with a random 1 to 3 seconds, and does not throw', function (float $fraction, int $expected) {
    fixRandomness($fraction);
    config(['fansapi.queue.account_limit' => 1]);
    $funnel = fn () => Redis::funnel('fansapi:account-slot:acct_a')->limit(1)->releaseAfter(60)->block(0);

    $funnel()->then(fn () => app(LimitAccountConcurrency::class)->handle($this->job, $this->next));

    $row = $this->profile->attempts()->sole();
    expect($this->ran)->toBeFalse()
        ->and($this->delivery->releaseDelay)->toBe($expected)
        ->and([$row->outcome, $row->held_reason])->toBe(['held', 'account_limit']);
})->with([[0.0, 1], [1.0, 3]]);

it('does not hold a healthy account because another account is full', function () {
    config(['fansapi.queue.account_limit' => 1]);
    $funnel = fn () => Redis::funnel('fansapi:account-slot:acct_other')->limit(1)->releaseAfter(60)->block(0);

    $funnel()->then(fn () => app(LimitAccountConcurrency::class)->handle($this->job, $this->next));

    expect($this->ran)->toBeTrue();
});

it('frees the account slot when the job throws', function () {
    config(['fansapi.queue.account_limit' => 1]);
    try {
        app(LimitAccountConcurrency::class)->handle($this->job, fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    app(LimitAccountConcurrency::class)->handle($this->job, $this->next);

    expect($this->ran)->toBeTrue();
});
