<?php

use App\Models\Profile;
use App\Queue\AttemptRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-23 10:00:00');
    $this->profile = Profile::factory()->create();
    $this->recorder = app(AttemptRecorder::class);
    $this->begin = fn (int $delivery = 1, string $job = 'job-1', ?Carbon $ready = null) => $this->recorder->begin(
        $this->profile, $job, $delivery, 'SafeResponseHandler', 'on', 'RUN1', $ready ?? now(),
    );
});
afterEach(fn () => Carbon::setTestNow());

it('begins an attempt as a running row with its ready and start times and the next request number', function () {
    Carbon::setTestNow('2026-12-23 10:00:07');

    $row = ($this->begin)(1, 'job-1', Carbon::parse('2026-12-23 10:00:00'));

    expect($row->outcome)->toBe('running')
        ->and($row->attempt)->toBe(1)
        ->and($row->upstream_attempt)->toBe(1)
        ->and($row->protection)->toBe('on')
        ->and($row->run_id)->toBe('RUN1')
        ->and($row->ready_at->toDateTimeString())->toBe('2026-12-23 10:00:00')
        ->and($row->started_at->toDateTimeString())->toBe('2026-12-23 10:00:07')
        ->and($row->finished_at)->toBeNull();
});

it('finishes an attempt with class, decision, delay and the time it will be ready again', function () {
    $row = ($this->begin)();
    Carbon::setTestNow('2026-12-23 10:00:02');

    $this->recorder->finish($row, [
        'outcome' => 'failed', 'failure_reason' => 'http_500', 'failure_class' => 'temporary',
        'decision' => 'retry', 'delay_ms' => 3000, 'http_status' => 500,
    ]);

    $row = $row->fresh();
    expect($row->outcome)->toBe('failed')
        ->and($row->decision)->toBe('retry')
        ->and($row->http_status)->toBe(500)
        ->and($row->finished_at->toDateTimeString())->toBe('2026-12-23 10:00:02')
        ->and($row->next_ready_at->toDateTimeString())->toBe('2026-12-23 10:00:05');
});

it('leaves no next ready time when the job is over', function () {
    $row = ($this->begin)();

    $this->recorder->finish($row, ['outcome' => 'applied', 'decision' => 'complete']);

    expect($row->fresh()->next_ready_at)->toBeNull();
});

it('stores a held attempt with its reason, without a request number and out of the upstream count', function () {
    $held = $this->recorder->hold($this->profile, 'job-1', 1, 'SafeResponseHandler', 'on', 'RUN1', now(), 'account_cooling', 6);
    $next = ($this->begin)(2);

    expect($held->outcome)->toBe('held')
        ->and($held->decision)->toBe('hold')
        ->and($held->held_reason)->toBe('account_cooling')
        ->and($held->upstream_attempt)->toBeNull()
        ->and($held->next_ready_at->toDateTimeString())->toBe('2026-12-23 10:00:06')
        ->and($next->upstream_attempt)->toBe(1);
});

it('counts temporary failures and rate-limit releases of a job from its finished rows', function () {
    $finish = fn (array $values, int $delivery) => $this->recorder->finish(($this->begin)($delivery), $values + ['outcome' => 'failed']);
    $finish(['failure_class' => 'rate_limited', 'decision' => 'release', 'failure_reason' => 'http_429'], 1);
    $finish(['failure_class' => 'rate_limited', 'decision' => 'release', 'failure_reason' => 'http_429'], 2);
    $finish(['failure_class' => 'temporary', 'decision' => 'retry', 'failure_reason' => 'http_500'], 3);
    $this->recorder->hold($this->profile, 'job-1', 4, 'SafeResponseHandler', 'on', 'RUN1', now(), 'profile_busy', 3);
    $finish(['failure_class' => 'rate_limited', 'decision' => 'release', 'failure_reason' => 'http_429'], 5);
    $other = $this->recorder->begin($this->profile, 'job-2', 1, 'SafeResponseHandler', 'on', 'RUN1', now());
    $this->recorder->finish($other, ['outcome' => 'failed', 'failure_class' => 'temporary', 'decision' => 'retry']);

    expect($this->recorder->temporaryFailures('job-1'))->toBe(1)
        ->and($this->recorder->rateLimitReleases('job-1'))->toBe(3)
        ->and($this->recorder->temporaryFailures('job-2'))->toBe(1)
        ->and($this->recorder->temporaryFailures('nobody'))->toBe(0);
});

it('closes an attempt left running when the job is delivered again, as a lost temporary failure', function () {
    ($this->begin)(1); // the worker died here: the row stays running
    Carbon::setTestNow('2026-12-23 10:01:30');

    $closed = $this->recorder->closeLostAttempts($this->profile, 'job-1');

    $row = $this->profile->attempts()->sole();
    expect($closed)->toBe(1)
        ->and($row->outcome)->toBe('failed')
        ->and($row->failure_reason)->toBe('attempt_lost')
        ->and($row->failure_class)->toBe('temporary')
        ->and($row->decision)->toBe('retry')
        ->and($row->finished_at->toDateTimeString())->toBe('2026-12-23 10:01:30')
        ->and($this->recorder->temporaryFailures('job-1'))->toBe(1)
        ->and($this->recorder->closeLostAttempts($this->profile, 'job-1'))->toBe(0);
});

it('does not close the running row of another job', function () {
    ($this->begin)(1, 'job-other');

    expect($this->recorder->closeLostAttempts($this->profile, 'job-1'))->toBe(0)
        ->and($this->profile->attempts()->sole()->outcome)->toBe('running');
});

it('numbers real requests per job, not per delivery', function () {
    $this->recorder->hold($this->profile, 'job-1', 1, 'SafeResponseHandler', 'on', 'RUN1', now(), 'profile_busy', 3);
    $first = ($this->begin)(2);
    $this->recorder->finish($first, ['outcome' => 'failed', 'decision' => 'retry', 'failure_class' => 'temporary']);
    $second = ($this->begin)(3);

    expect([$first->upstream_attempt, $second->upstream_attempt])->toBe([1, 2]);
});

it('knows when the job is ready again from its last row', function () {
    $this->recorder->hold($this->profile, 'job-1', 1, 'SafeResponseHandler', 'on', 'RUN1', now(), 'account_cooling', 9);

    expect($this->recorder->nextReadyAt('job-1')->toDateTimeString())->toBe('2026-12-23 10:00:09')
        ->and($this->recorder->nextReadyAt('nobody'))->toBeNull();
});
