<?php

use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\FailureReason;
use App\Refresh\RefreshOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('stores class, decision, timing, both attempt numbers and the run on an attempt row', function () {
    $profile = Profile::factory()->create();

    $attempt = RefreshAttempt::create([
        'profile_id' => $profile->id,
        'job_uuid' => 'job-1',
        'attempt' => 3,
        'handler' => 'SafeResponseHandler',
        'outcome' => RefreshOutcome::Failed->value,
        'failure_reason' => FailureReason::RateLimitExhausted,
        'failure_class' => 'rate_limited',
        'decision' => 'give_up',
        'delay_ms' => 4500,
        'held_reason' => null,
        'protection' => 'on',
        'run_id' => '01JTESTRUN0000000000000000',
        'upstream_attempt' => 2,
        'ready_at' => '2026-12-23 10:00:00.123456',
        'started_at' => '2026-12-23 10:00:01.250000',
        'finished_at' => '2026-12-23 10:00:01.900000',
        'next_ready_at' => '2026-12-23 10:00:06.400000',
    ])->fresh();

    expect($attempt->attempt)->toBe(3)
        ->and($attempt->upstream_attempt)->toBe(2)
        ->and($attempt->failure_class)->toBe('rate_limited')
        ->and($attempt->decision)->toBe('give_up')
        ->and($attempt->delay_ms)->toBe(4500)
        ->and($attempt->protection)->toBe('on')
        ->and($attempt->run_id)->toBe('01JTESTRUN0000000000000000')
        ->and($attempt->getRawOriginal('ready_at'))->toContain('.123456')
        ->and($attempt->getRawOriginal('started_at'))->toContain('.25');
});

it('has the outcomes running and held, and the new failure reasons', function () {
    expect(RefreshOutcome::Running->value)->toBe('running')
        ->and(RefreshOutcome::Held->value)->toBe('held')
        ->and(FailureReason::AttemptLost)->toBe('attempt_lost')
        ->and(FailureReason::PendingTimeExceeded)->toBe('pending_time_exceeded')
        ->and(FailureReason::RateLimitExhausted)->toBe('rate_limit_exhausted');
});

it('stores a held attempt without a request number or a failure', function () {
    $profile = Profile::factory()->create();

    $attempt = RefreshAttempt::create([
        'profile_id' => $profile->id,
        'job_uuid' => 'job-2',
        'attempt' => 1,
        'handler' => 'SafeResponseHandler',
        'outcome' => RefreshOutcome::Held->value,
        'decision' => 'hold',
        'held_reason' => 'account_cooling',
    ])->fresh();

    expect($attempt->upstream_attempt)->toBeNull()->and($attempt->failure_reason)->toBeNull();
});
