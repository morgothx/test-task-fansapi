<?php

use App\Workload\WorkloadComparison;
use App\Workload\WorkloadReport;

function sampleData(array $overrides = []): array
{
    $figures = fn (array $over = []) => $over + [
        'jobs' => 3, 'jobs_finished' => 3, 'jobs_unfinished' => 0, 'upstream_attempts' => 4, 'held_attempts' => 1,
        'recorded_successes' => 3, 'expected_data_refreshes' => 3, 'attempts_per_recorded_success' => 1.33,
        'attempts_per_expected_refresh' => 1.33, 'wait_max_seconds' => 1.0, 'wait_avg_seconds' => 0.77, 'worker_busy_seconds' => 3.7, 'recovery_breakdown' => null, 'peak_concurrent' => 2,
        'unfinished_oldest_age_seconds' => null, 'damaged_profiles' => 0, 'drain_seconds' => 11.0, 'recovery_seconds' => null,
    ];

    return array_replace_recursive([
        'header' => [
            'date' => '2026-12-23 10:00:00 UTC', 'commit' => 'abc1234', 'handlers_seen' => ['SafeResponseHandler'], 'protections_seen' => ['on'],
            'settings' => ['burst_account' => 'acct_burst', 'profiles_per_account' => 2, 'burst_seconds' => 20, 'worker_processes' => 3, 'account_limit' => 2, 'job_timeout' => 30],
        ],
        'metrics' => [
            'accounts' => ['acct_burst' => $figures(['recovery_seconds' => 6.0, 'recovery_breakdown' => ['cleared_to_ready' => 4.0, 'ready_to_start' => 1.0, 'attempt' => 1.0]]), 'acct_ok' => $figures(['held_attempts' => 0])],
            'total' => $figures(),
            'reconciliation' => ['acct_burst' => [429 => ['rows' => 1, 'upstream' => 1, 'difference' => 0], 200 => ['rows' => 2, 'upstream' => 3, 'difference' => -1]]],
        ],
        'trail' => [['delivery' => 1, 'request' => 1, 'outcome' => 'failed', 'http_status' => 429, 'decision' => 'release', 'held_reason' => null, 'delay_ms' => 5000, 'started_at' => '10:00:00.500']],
    ], $overrides);
}

it('writes the header with date, handler and mode seen in the attempts, commit and the workload numbers', function () {
    $markdown = app(WorkloadReport::class)->markdown(sampleData());

    expect($markdown)->toContain('2026-12-23 10:00:00 UTC')
        ->toContain('SafeResponseHandler')
        ->toContain('abc1234')
        ->toContain('worker_processes')
        ->toContain('account_limit');
});

it('shows every figure the requirement names, per account and in total', function () {
    $markdown = app(WorkloadReport::class)->markdown(sampleData());

    foreach (['Upstream attempts', 'Held attempts', 'Recorded successes', 'Expected-data refreshes', 'Attempts per recorded success', 'Attempts per expected-data refresh', 'Longest wait', 'Peak concurrent', 'Unfinished jobs', 'Damaged profiles', 'Drain time', 'Recovery after the burst cleared', 'acct_burst', 'acct_ok', 'Total'] as $label) {
        expect($markdown)->toContain($label);
    }
});

it('says "not computable" instead of a number when there is no success to divide by', function () {
    $data = sampleData();
    $data['metrics']['total']['attempts_per_recorded_success'] = null;

    expect(app(WorkloadReport::class)->markdown($data))->toContain('not computable');
});

it('flags a difference between the attempt rows and the upstream count', function () {
    $markdown = app(WorkloadReport::class)->markdown(sampleData());

    expect($markdown)->toContain('DIFFERENCE')->and($markdown)->toContain('rows 2 | upstream 3');
});

it('explains the waits and breaks the recovery down', function () {
    $markdown = app(WorkloadReport::class)->markdown(sampleData());

    expect($markdown)->toContain('Reading the waits')->toContain('3.7 s of worker time')
        ->toContain('Where the recovery of acct_burst went')->toContain('4 s: from the limit clearing');
});

it('prints the ordered trail of a throttled profile', function () {
    expect(app(WorkloadReport::class)->markdown(sampleData()))->toContain('release')->toContain('10:00:00.500');
});

it('puts the two runs side by side', function () {
    $before = sampleData(['header' => ['handlers_seen' => ['BrokenResponseHandler'], 'protections_seen' => ['off']], 'metrics' => ['total' => ['damaged_profiles' => 3, 'upstream_attempts' => 6]]]);
    $after = sampleData();

    $middle = sampleData(['header' => ['handlers_seen' => ['SafeResponseHandler'], 'protections_seen' => ['off']]]);
    $markdown = app(WorkloadComparison::class)->markdown($before, $middle, $after);

    expect($markdown)->toContain('BrokenResponseHandler')->toContain('SafeResponseHandler')
        ->toContain('Damaged profiles')->toContain('| 3 | 0 | 0 |')
        ->toContain('Broken + protection off | Safe + protection off | Safe + protection on');
});

it('writes the comparison file from two data files', function () {
    $dir = storage_path('framework/testing/workload');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/before.json', json_encode(sampleData()));
    File::put($dir.'/after.json', json_encode(sampleData()));

    $this->artisan('workload:compare', ['runs' => ['storage/framework/testing/workload/before.json', 'storage/framework/testing/workload/after.json'], '--output' => 'storage/framework/testing/workload/out.md'])
        ->assertSuccessful();

    expect(File::get($dir.'/out.md'))->toContain('Workload comparison');
    File::deleteDirectory($dir);
});

it('needs at least two runs', function () {
    $this->artisan('workload:compare', ['runs' => ['one.json']])->assertFailed();
});

it('stops when a data file is missing', function () {
    $this->artisan('workload:compare', ['runs' => ['nope.json', 'nope2.json']])->assertFailed();
});
