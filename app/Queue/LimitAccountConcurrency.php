<?php

namespace App\Queue;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Closure;
use Illuminate\Support\Facades\Redis;

/**
 * At most `account_limit` simultaneous attempts per account, below the number of worker processes, so one account
 * cannot take every worker. A full account is a hold (not an error): a funnel that cannot give a slot is turned
 * into a release. Slots expire on their own, so a dead worker cannot keep one.
 */
class LimitAccountConcurrency
{
    public function handle(RefreshProfileJob $job, Closure $next): mixed
    {
        $account = Profile::whereKey($job->profileId)->value('account');

        if ($account === null) {
            return $next($job);
        }

        return Redis::funnel('fansapi:account-slot:'.$account)
            ->limit(config('fansapi.queue.account_limit'))
            ->releaseAfter(config('fansapi.queue.slot_seconds'))
            ->block(0)
            ->then(
                fn () => $next($job),
                function () use ($job) {
                    $delay = app(Randomness::class)->between(config('fansapi.queue.account_limit_delay_min'), config('fansapi.queue.account_limit_delay_max'));
                    app(HoldAttempt::class)->put($job, HoldAttempt::AccountLimit, (int) ceil($delay));
                },
            );
    }
}
