<?php

namespace App\Queue;

use App\Jobs\RefreshProfileJob;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Only one attempt of a profile runs at a time. The lock outlives the job timeout (a live job keeps it) and expires
 * before the queue delivers a dead worker's job again (a dead worker loses it). Only the owner releases it.
 */
class RunOneAttemptPerProfile
{
    public function handle(RefreshProfileJob $job, Closure $next): mixed
    {
        $lock = Cache::lock('fansapi:profile-run:'.$job->profileId, config('fansapi.queue.slot_seconds'));

        if (! $lock->get()) {
            $delay = app(Randomness::class)->between(config('fansapi.queue.profile_busy_delay_min'), config('fansapi.queue.profile_busy_delay_max'));
            app(HoldAttempt::class)->put($job, HoldAttempt::ProfileBusy, (int) ceil($delay));

            return null;
        }

        try {
            return $next($job);
        } finally {
            $lock->release();
        }
    }
}
