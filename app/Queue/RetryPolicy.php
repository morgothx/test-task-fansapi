<?php

namespace App\Queue;

use App\Refresh\FailureReason;

/**
 * Decides what happens after a failed attempt. A pure function of the failure and the budgets already spent;
 * every random delay comes from the replaceable Randomness source.
 *
 *  - permanent: give up.
 *  - rate limited: release for the announced time (bounded, plus a spread) or a random range; own budget.
 *  - temporary: retry with a doubling, bounded, jittered delay; own budget.
 *  - protection off: give up on everything (one attempt, as before this spec).
 */
class RetryPolicy
{
    public function __construct(private readonly Randomness $random) {}

    /**
     * @param  int  $temporaryFailures  temporary failures of the job so far, INCLUDING this one
     * @param  int  $rateLimitReleases  rate-limit releases already used, NOT including this one
     */
    public function decide(FailureClass $class, string $reason, ?int $announcedSeconds, int $temporaryFailures, int $rateLimitReleases, bool $protectionOn): RetryDecision
    {
        if (! $protectionOn || $class === FailureClass::Permanent) {
            return RetryDecision::giveUp($reason);
        }

        return $class === FailureClass::RateLimited
            ? $this->rateLimited($reason, $announcedSeconds, $rateLimitReleases)
            : $this->temporary($reason, $temporaryFailures);
    }

    private function temporary(string $reason, int $failures): RetryDecision
    {
        $queue = config('fansapi.queue');

        if ($failures >= $queue['temporary_attempts']) {
            return RetryDecision::giveUp($reason);
        }

        $step = min($queue['backoff_max'], $queue['backoff_base'] * (2 ** ($failures - 1)));

        return new RetryDecision(AttemptDecision::Retry, (int) ceil($this->random->between($step / 2, $step)));
    }

    private function rateLimited(string $reason, ?int $announced, int $releasesUsed): RetryDecision
    {
        $queue = config('fansapi.queue');

        if ($releasesUsed >= $queue['rate_limit_releases']) {
            return RetryDecision::giveUp(FailureReason::RateLimitExhausted);
        }

        $delay = $announced === null
            ? $this->random->between($queue['rate_limit_delay_min'], $queue['rate_limit_delay_max'])
            : min($queue['retry_after_cap'], $announced) + $this->random->between(0, $queue['cooling_jitter']);

        return new RetryDecision(AttemptDecision::Release, (int) ceil($delay));
    }
}
