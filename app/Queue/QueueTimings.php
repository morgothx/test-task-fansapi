<?php

namespace App\Queue;

use App\Jobs\RefreshProfileJob;

/**
 * The timeout chain that keeps two workers off the same attempt, as one checked object.
 *
 *   HTTP timeout < job timeout < supervisor timeout < retry_after      (strict)
 *   job timeout < run lock and account slot lifetime < retry_after
 *   per-account limit < worker processes
 *
 * A live attempt ends by itself (HTTP), then by the job timeout, then by the supervisor; only after retry_after
 * does the queue hand the job to another worker, and by then the dead attempt's lock has expired.
 */
class QueueTimings
{
    /**
     * @return array<string, int|float|bool>
     */
    public function values(?RefreshProfileJob $job = null): array
    {
        $job ??= new RefreshProfileJob(0);
        $supervisors = collect(config('horizon.environments'))->flatten(1);

        return [
            'http_timeout' => (float) config('fansapi.upstream.http_timeout'),
            'job_timeout' => $job->timeout,
            'supervisor_timeout' => (int) config('horizon.defaults.supervisor-1.timeout'),
            'retry_after' => (int) config('queue.connections.redis.retry_after'),
            'slot_seconds' => (int) config('fansapi.queue.slot_seconds'),
            'account_limit' => (int) config('fansapi.queue.account_limit'),
            'worker_processes' => (int) $supervisors->map(fn (array $supervisor) => $supervisor['maxProcesses'])->min(),
            'max_pending_seconds' => app(RetryBudgets::class)->maxPendingSeconds(),
            'unique_lock_seconds' => app(RetryBudgets::class)->uniqueSeconds(),
            'pcntl_loaded' => extension_loaded('pcntl'),
        ];
    }

    /** @return array<int, string> one sentence per broken rule, naming the values; empty when the order holds */
    public function violations(?RefreshProfileJob $job = null): array
    {
        $v = $this->values($job);
        $broken = [];

        $rules = [
            [$v['http_timeout'] < $v['job_timeout'], "HTTP timeout ({$v['http_timeout']} s) must be below the job timeout ({$v['job_timeout']} s)"],
            [$v['job_timeout'] < $v['supervisor_timeout'], "job timeout ({$v['job_timeout']} s) must be below the supervisor timeout ({$v['supervisor_timeout']} s)"],
            [$v['supervisor_timeout'] < $v['retry_after'], "supervisor timeout ({$v['supervisor_timeout']} s) must be below retry_after ({$v['retry_after']} s)"],
            [$v['slot_seconds'] > $v['job_timeout'], "run lock and account slot ({$v['slot_seconds']} s) must be above the job timeout ({$v['job_timeout']} s)"],
            [$v['slot_seconds'] < $v['retry_after'], "run lock and account slot ({$v['slot_seconds']} s) must be below retry_after ({$v['retry_after']} s)"],
            [$v['account_limit'] < $v['worker_processes'], "per-account limit ({$v['account_limit']}) must be below the worker processes ({$v['worker_processes']})"],
            [$v['pcntl_loaded'], 'the pcntl extension must be loaded: without it the job timeout cannot stop a worker'],
        ];

        foreach ($rules as [$holds, $message]) {
            if (! $holds) {
                $broken[] = $message;
            }
        }

        return $broken;
    }
}
