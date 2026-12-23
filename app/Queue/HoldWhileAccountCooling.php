<?php

namespace App\Queue;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Closure;

/**
 * First middleware, takes no lock: while the account of the job is cooling after a rate limit, the job goes back
 * for the rest of the cooling plus a random spread (so held jobs do not return in the same second) and no worker
 * time is spent on it.
 */
class HoldWhileAccountCooling
{
    public function handle(RefreshProfileJob $job, Closure $next): mixed
    {
        $account = Profile::whereKey($job->profileId)->value('account');
        $remaining = $account === null ? 0 : app(AccountThrottle::class)->remainingSeconds($account);

        if ($remaining === 0) {
            return $next($job);
        }

        $spread = app(Randomness::class)->between(0, config('fansapi.queue.cooling_jitter'));
        app(HoldAttempt::class)->put($job, HoldAttempt::AccountCooling, (int) ceil($remaining + $spread));

        return null;
    }
}
