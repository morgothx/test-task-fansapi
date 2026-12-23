<?php

use App\Models\Profile;
use App\Workload\WorkloadMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-23 10:01:00');
    $make = fn (string $account, string $name, int $likes = 121000, int $revision = 11) => Profile::factory()->create([
        'account' => $account, 'username' => $name, 'likes' => $likes, 'revision' => $revision,
    ]);
    $this->p1 = $make('acct_burst', 'workload_burst_01');
    $this->p2 = $make('acct_burst', 'workload_burst_02');
    $this->p3 = $make('acct_ok', 'workload_ok_01');

    $this->row = function (Profile $profile, string $job, array $values, string $run = 'R1') {
        $profile->attempts()->create($values + [
            'job_uuid' => $job, 'attempt' => 1, 'handler' => 'SafeResponseHandler', 'protection' => 'on', 'run_id' => $run,
            'outcome' => 'applied', 'decision' => 'complete',
        ]);
    };
    $t = fn (string $time) => '2026-12-23 '.$time;

    // job-1 (burst): 429, held while cooling, then applied
    ($this->row)($this->p1, 'job-1', ['upstream_attempt' => 1, 'outcome' => 'failed', 'failure_reason' => 'http_429', 'failure_class' => 'rate_limited', 'decision' => 'release', 'http_status' => 429, 'delay_ms' => 5000, 'ready_at' => $t('10:00:00'), 'started_at' => $t('10:00:00.5'), 'finished_at' => $t('10:00:01'), 'next_ready_at' => $t('10:00:06')]);
    ($this->row)($this->p1, 'job-1', ['attempt' => 2, 'outcome' => 'held', 'decision' => 'hold', 'held_reason' => 'account_cooling', 'ready_at' => $t('10:00:06'), 'started_at' => $t('10:00:06'), 'finished_at' => $t('10:00:06'), 'next_ready_at' => $t('10:00:09')]);
    ($this->row)($this->p1, 'job-1', ['attempt' => 3, 'upstream_attempt' => 2, 'http_status' => 200, 'ready_at' => $t('10:00:09'), 'started_at' => $t('10:00:10'), 'finished_at' => $t('10:00:11')]);
    // job-2 (burst): applied, overlapping job-1's first attempt in time
    ($this->row)($this->p2, 'job-2', ['upstream_attempt' => 1, 'http_status' => 200, 'ready_at' => $t('10:00:00'), 'started_at' => $t('10:00:00.8'), 'finished_at' => $t('10:00:02')]);
    // job-3 (healthy): applied at once
    ($this->row)($this->p3, 'job-3', ['upstream_attempt' => 1, 'http_status' => 200, 'ready_at' => $t('10:00:00'), 'started_at' => $t('10:00:00'), 'finished_at' => $t('10:00:01')]);

    $this->run = [
        'run_id' => 'R1',
        'burst_account' => 'acct_burst',
        'burst_cleared_at' => $t('10:00:05'),
        'jobs' => ['acct_burst' => 2, 'acct_ok' => 1],
        'profiles' => ['acct_burst' => [$this->p1->id, $this->p2->id], 'acct_ok' => [$this->p3->id]],
        'expected' => ['likes' => 121000, 'revision' => 11],
        'baseline' => ['likes' => 120000, 'revision' => 10],
        'upstream_counts' => ['acct_burst' => [200 => 2, 429 => 1], 'acct_ok' => [200 => 1]],
    ];
});
afterEach(fn () => Carbon::setTestNow());

it('counts upstream attempts and held attempts apart', function () {
    $metrics = app(WorkloadMetrics::class)->compute($this->run);

    expect($metrics['accounts']['acct_burst'])->toMatchArray(['upstream_attempts' => 3, 'held_attempts' => 1, 'jobs' => 2])
        ->and($metrics['accounts']['acct_ok'])->toMatchArray(['upstream_attempts' => 1, 'held_attempts' => 0])
        ->and($metrics['total'])->toMatchArray(['upstream_attempts' => 4, 'held_attempts' => 1, 'jobs' => 3]);
});

it('counts recorded successes and refreshes that hold the expected data, and the attempts for each', function () {
    $total = app(WorkloadMetrics::class)->compute($this->run)['total'];

    expect($total)->toMatchArray(['jobs_finished' => 3, 'jobs_unfinished' => 0, 'recorded_successes' => 3, 'expected_data_refreshes' => 3])
        ->and($total['attempts_per_recorded_success'])->toBe(round(4 / 3, 2))
        ->and($total['attempts_per_expected_refresh'])->toBe(round(4 / 3, 2));
});

it('says the attempts per success cannot be computed when there is no success', function () {
    $this->p3->attempts()->delete();
    $this->p1->attempts()->delete();
    $this->p2->attempts()->delete();
    Profile::query()->update(['likes' => 120000, 'revision' => 10]);

    $total = app(WorkloadMetrics::class)->compute($this->run)['total'];

    expect($total['attempts_per_recorded_success'])->toBeNull()->and($total['attempts_per_expected_refresh'])->toBeNull()
        ->and($total['jobs_unfinished'])->toBe(3);
});

it('measures the wait of every attempt from its ready time to its start', function () {
    $burst = app(WorkloadMetrics::class)->compute($this->run)['accounts']['acct_burst'];

    // job-1: 0.5 s and 1 s, job-2: 0.8 s
    expect($burst['wait_max_seconds'])->toBe(1.0)->and($burst['wait_avg_seconds'])->toBe(round((0.5 + 1.0 + 0.8) / 3, 2));
});

it('finds the peak number of attempts running at once for an account', function () {
    $metrics = app(WorkloadMetrics::class)->compute($this->run)['accounts'];

    expect($metrics['acct_burst']['peak_concurrent'])->toBe(2)->and($metrics['acct_ok']['peak_concurrent'])->toBe(1);
});

it('reports the drain time and how long the burst account took to recover after its limit cleared', function () {
    $metrics = app(WorkloadMetrics::class)->compute($this->run);

    expect($metrics['total']['drain_seconds'])->toBe(11.0)
        ->and($metrics['accounts']['acct_burst']['recovery_seconds'])->toBe(6.0)
        ->and($metrics['accounts']['acct_ok']['recovery_seconds'])->toBeNull();
});

it('lists a job that never finished as unfinished and gives the age of the oldest', function () {
    $this->p2->attempts()->delete();
    ($this->row)($this->p2, 'job-2', ['upstream_attempt' => 1, 'outcome' => 'failed', 'failure_class' => 'temporary', 'decision' => 'retry', 'http_status' => 500, 'ready_at' => '2026-12-23 10:00:00', 'started_at' => '2026-12-23 10:00:00', 'finished_at' => '2026-12-23 10:00:01', 'next_ready_at' => '2026-12-23 10:00:30']);

    $total = app(WorkloadMetrics::class)->compute($this->run)['total'];

    expect($total['jobs_finished'])->toBe(2)->and($total['jobs_unfinished'])->toBe(1)
        ->and($total['unfinished_oldest_age_seconds'])->toBe(30.0); // ready since 10:00:30, now 10:01:00
});

it('does not read the rows of another run', function () {
    ($this->row)($this->p3, 'job-old', ['upstream_attempt' => 1, 'outcome' => 'failed', 'failure_class' => 'permanent', 'decision' => 'give_up', 'ready_at' => '2026-12-23 09:00:00', 'started_at' => '2026-12-23 09:00:00', 'finished_at' => '2026-12-23 09:00:01'], 'R0');

    $metrics = app(WorkloadMetrics::class)->compute($this->run);

    expect($metrics['total']['upstream_attempts'])->toBe(4)->and($metrics['total']['wait_max_seconds'])->toBe(1.0);
});

it('counts profiles whose stored data is neither the baseline nor the expected data as damaged', function () {
    $this->p1->update(['likes' => 0, 'revision' => 11]);   // the broken handler's signature: likes read as 0
    $this->p2->update(['likes' => 120000, 'revision' => 10]); // untouched baseline: not damaged, just not refreshed

    $total = app(WorkloadMetrics::class)->compute($this->run)['total'];

    expect($total['damaged_profiles'])->toBe(1)->and($total['expected_data_refreshes'])->toBe(1);
});

it('reconciles the attempt rows with what the upstream says it sent, and flags a difference', function () {
    $ok = app(WorkloadMetrics::class)->compute($this->run)['reconciliation'];
    $this->run['upstream_counts']['acct_burst'][429] = 3;
    $off = app(WorkloadMetrics::class)->compute($this->run)['reconciliation'];

    expect($ok['acct_burst'][429])->toBe(['rows' => 1, 'upstream' => 1, 'difference' => 0])
        ->and($off['acct_burst'][429])->toBe(['rows' => 1, 'upstream' => 3, 'difference' => -2])
        ->and($off['acct_ok'][200]['difference'])->toBe(0);
});

it('returns the ordered trail of one profile for the report', function () {
    $trail = app(WorkloadMetrics::class)->trail($this->p1->id, 'R1');

    expect(array_column($trail, 'outcome'))->toBe(['failed', 'held', 'applied'])
        ->and(array_column($trail, 'decision'))->toBe(['release', 'hold', 'complete'])
        ->and($trail[1]['held_reason'])->toBe('account_cooling');
});

it('reports the handler and protection mode that the attempts of the run really used', function () {
    ($this->row)($this->p3, 'job-3b', ['handler' => 'BrokenResponseHandler', 'protection' => 'off', 'upstream_attempt' => 1]);

    $seen = app(WorkloadMetrics::class)->seen('R1');

    expect($seen['handlers'])->toBe(['BrokenResponseHandler', 'SafeResponseHandler'])->and($seen['protections'])->toBe(['off', 'on']);
});

it('gives no recovery time when every job finished before the limit cleared', function () {
    $this->run['burst_cleared_at'] = '2026-12-23 10:05:00';

    expect(app(WorkloadMetrics::class)->compute($this->run)['accounts']['acct_burst']['recovery_seconds'])->toBeNull();
});

it('adds up the worker time used by the attempts of an account', function () {
    $metrics = app(WorkloadMetrics::class)->compute($this->run);

    // burst: 0.5 s (job-1 first), 1 s (job-1 last), 1.2 s (job-2); healthy: 1 s
    expect($metrics['accounts']['acct_burst']['worker_busy_seconds'])->toBe(2.7)
        ->and($metrics['accounts']['acct_ok']['worker_busy_seconds'])->toBe(1.0)
        ->and($metrics['total']['worker_busy_seconds'])->toBe(3.7);
});

it('splits the recovery of the burst account into the delay still running, the wait for a worker and the attempt', function () {
    $metrics = app(WorkloadMetrics::class)->compute($this->run);

    expect($metrics['accounts']['acct_burst']['recovery_breakdown'])->toBe(['cleared_to_ready' => 4.0, 'ready_to_start' => 1.0, 'attempt' => 1.0])
        ->and($metrics['accounts']['acct_ok']['recovery_breakdown'])->toBeNull();
});
