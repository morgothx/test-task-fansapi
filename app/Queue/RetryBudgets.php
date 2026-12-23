<?php

namespace App\Queue;

/**
 * The longest time a refresh can legitimately stay pending, derived from the retry budgets.
 *
 * A temporary failure costs the larger of "backoff + HTTP timeout" and the queue's redelivery time
 * (`retry_after`): the slowest temporary failure is a timed-out job, which only comes back when the
 * queue delivers it again. A rate-limit release costs the announced-delay cap, the spread and one HTTP
 * attempt. The margin also covers the time a job waits in the queue before a worker takes it
 * (retryUntil counts from dispatch) and the holds, which spend no budget.
 */
class RetryBudgets
{
    /** Extra seconds the unique lock outlives the pending-time ceiling. */
    private const LOCK_SLACK = 60;

    public function maxPendingSeconds(): int
    {
        $queue = config('fansapi.queue');
        $http = (float) config('fansapi.upstream.http_timeout');
        $redelivery = (float) config('queue.connections.redis.retry_after');

        $temporary = $queue['temporary_attempts'] * max($queue['backoff_max'] + $http, $redelivery);
        $rateLimit = $queue['rate_limit_releases'] * ($queue['retry_after_cap'] + $queue['cooling_jitter'] + $http);

        return (int) ceil($temporary + $rateLimit + $queue['pending_margin']);
    }

    /** Lifetime of the unique-job lock: it must outlive the longest pending time. */
    public function uniqueSeconds(): int
    {
        return $this->maxPendingSeconds() + self::LOCK_SLACK;
    }
}
