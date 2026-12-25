<?php

use App\Queue\QueueTimings;

/*
 | The number of worker processes is the lever for resuming a backed-up queue in steps, so the production supervisor
 | reads it from HORIZON_MAX_PROCESSES (10 when it is not set). The per-account limit must stay below it, and
 | QueueTimings and `fansapi:check-queue` must judge the value that is really in force, not a copy of it.
 */

function horizonConfigWith(?string $maxProcesses): array
{
    $previous = $_ENV['HORIZON_MAX_PROCESSES'] ?? null;
    $maxProcesses === null ? $_ENV['HORIZON_MAX_PROCESSES'] = '' : $_ENV['HORIZON_MAX_PROCESSES'] = $maxProcesses;

    try {
        return require config_path('horizon.php');
    } finally {
        $previous === null ? $_ENV['HORIZON_MAX_PROCESSES'] = '' : $_ENV['HORIZON_MAX_PROCESSES'] = $previous;
    }
}

it('reads the production worker count from HORIZON_MAX_PROCESSES', function () {
    expect(horizonConfigWith('5')['environments']['production']['supervisor-1']['maxProcesses'])->toBe(5);
});

it('uses 10 production workers when HORIZON_MAX_PROCESSES is not set', function () {
    expect(horizonConfigWith(null)['environments']['production']['supervisor-1']['maxProcesses'])->toBe(10);
});

it('judges the worker count that is in force: a ramp step at or below the per-account limit breaks the isolation', function (int $processes, bool $holds) {
    config([
        'fansapi.queue.account_limit' => 2,
        'horizon.environments.production.supervisor-1.maxProcesses' => $processes,
        'horizon.environments.local.supervisor-1.maxProcesses' => 10,
    ]);

    $violations = app(QueueTimings::class)->violations();

    expect(app(QueueTimings::class)->values()['worker_processes'])->toBe($processes)
        ->and($violations === [])->toBe($holds);
    $this->artisan('fansapi:check-queue')->assertExitCode($holds ? 0 : 1);
})->with([
    'two processes with a limit of two' => [2, false],
    'three processes with a limit of two' => [3, true],
    'five processes' => [5, true],
]);
