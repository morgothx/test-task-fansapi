<?php

use App\Jobs\RefreshProfileJob;
use App\Queue\QueueTimings;

/*
 | The order that keeps two workers off the same attempt:
 |   HTTP timeout < job timeout < supervisor timeout < retry_after
 |   job timeout < run lock and account slot lifetime < retry_after
 |   per-account limit < worker processes
 */

it('has the timeouts in order with the shipped settings', function () {
    $timings = app(QueueTimings::class);

    expect($timings->violations())->toBe([])
        ->and($timings->values())->toMatchArray([
            'http_timeout' => 5.0, 'job_timeout' => 30, 'supervisor_timeout' => 60, 'retry_after' => 90, 'slot_seconds' => 60,
        ]);
});

it('names the values that break the order', function (array $config, string $expected) {
    config($config);

    $violations = app(QueueTimings::class)->violations();

    expect($violations)->not->toBe([])
        ->and(implode("\n", $violations))->toContain($expected);
})->with([
    'http timeout not below the job timeout' => [['fansapi.upstream.http_timeout' => 30], 'HTTP timeout (30'],
    'job timeout not below the supervisor timeout' => [['fansapi.job_timeout' => 60], 'job timeout (60'],
    'supervisor timeout not below retry_after' => [['queue.connections.redis.retry_after' => 60], 'supervisor timeout (60'],
    'slot not above the job timeout' => [['fansapi.queue.slot_seconds' => 30], 'run lock and account slot (30'],
    'slot not below retry_after' => [['fansapi.queue.slot_seconds' => 90], 'run lock and account slot (90'],
    'account limit not below the worker processes' => [['fansapi.queue.account_limit' => 3], 'per-account limit (3'],
]);

it('reads the timeout the job itself declares, not only the setting', function () {
    config(['fansapi.job_timeout' => 45]);
    $job = new RefreshProfileJob(1);
    config(['fansapi.job_timeout' => 30]); // the setting changes after the job was built

    expect(app(QueueTimings::class)->values($job)['job_timeout'])->toBe(45);
});

it('compares against the smallest worker count of every Horizon environment', function () {
    config(['horizon.environments.production.supervisor-1.maxProcesses' => 2]);

    expect(app(QueueTimings::class)->values()['worker_processes'])->toBe(2);
});

it('requires the process-control extension, which the job timeout relies on to kill a worker', function () {
    expect(app(QueueTimings::class)->values()['pcntl_loaded'])->toBe(extension_loaded('pcntl'));
});

it('prints the values and succeeds when the order holds', function () {
    $this->artisan('fansapi:check-queue')
        ->expectsOutputToContain('job timeout (s)')
        ->expectsOutputToContain('Timeout order holds')
        ->assertSuccessful();
});

it('fails and names the broken rule when the order is wrong', function () {
    config(['fansapi.job_timeout' => 60]);

    $this->artisan('fansapi:check-queue')
        ->expectsOutputToContain('job timeout (60 s) must be below the supervisor timeout (60 s)')
        ->assertFailed();
});
