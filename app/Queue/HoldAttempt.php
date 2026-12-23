<?php

namespace App\Queue;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Refresh\ResponseHandler;
use Illuminate\Support\Facades\Log;

/**
 * Puts a job back without a request: one attempt row (outcome held), one log line, one release.
 * A hold spends no retry budget; it is bounded only by the job's maximum pending time.
 */
class HoldAttempt
{
    public const AccountCooling = 'account_cooling';

    public const AccountLimit = 'account_limit';

    public const ProfileBusy = 'profile_busy';

    public function __construct(
        private readonly AttemptRecorder $recorder,
        private readonly ResponseHandler $handler,
    ) {}

    public function put(RefreshProfileJob $job, string $reason, int $delaySeconds): void
    {
        $profile = Profile::find($job->profileId);

        if ($profile !== null) {
            $this->recorder->hold(
                $profile,
                $job->jobId(),
                $job->delivery(),
                $this->handler::class,
                $job->protection,
                $job->runId,
                $this->recorder->readyAt($job->jobId(), $job->dispatchedAt),
                $reason,
                $delaySeconds,
            );

            Log::info('attempt held', [
                'account' => $profile->account,
                'profile' => $profile->username,
                'job_id' => $job->jobId(),
                'attempt' => $job->delivery(),
                'decision' => AttemptDecision::Hold->value,
                'held_reason' => $reason,
                'delay_ms' => $delaySeconds * 1000,
            ]);
        }

        $job->release($delaySeconds);
    }
}
