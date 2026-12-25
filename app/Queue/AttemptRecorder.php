<?php

namespace App\Queue;

use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\FailureReason;
use App\Refresh\RefreshOutcome;
use Carbon\CarbonInterface;

/**
 * The only writer of attempt rows. One row per delivery of a job: either a held row (the job was put back
 * without a request) or an attempt row that starts `running` and is closed by `finish`. The retry budgets of a
 * job are counted from these rows, so they survive a worker that dies and are visible to anyone with the table.
 */
class AttemptRecorder
{
    /**
     * Close the attempts of this job that were left running by a worker that died (killed on a timeout, crashed).
     * The outcome of such an attempt is unknown: it counts as a temporary failure, never as a success.
     *
     * @return int how many attempts were closed
     */
    public function closeLostAttempts(Profile $profile, string $jobId): int
    {
        return $profile->attempts()
            ->where('job_uuid', $jobId)
            ->where('outcome', RefreshOutcome::Running->value)
            ->update([
                'outcome' => RefreshOutcome::Failed->value,
                'failure_reason' => FailureReason::AttemptLost,
                'failure_class' => FailureClass::Temporary->value,
                'decision' => AttemptDecision::Retry->value,
                'finished_at' => now()->format('Y-m-d H:i:s.u'),
            ]);
    }

    /**
     * Close the attempts of this job left "running" by an exception the job did not plan for. No failure class: the
     * retry budgets count only failures the policy knows, and an unexpected one has its own limit (maxExceptions).
     */
    public function closeUnexpected(Profile $profile, string $jobId): int
    {
        return $profile->attempts()
            ->where('job_uuid', $jobId)
            ->where('outcome', RefreshOutcome::Running->value)
            ->update([
                'outcome' => RefreshOutcome::Failed->value,
                'failure_reason' => FailureReason::UnexpectedError,
                'decision' => AttemptDecision::Retry->value,
                'finished_at' => now()->format('Y-m-d H:i:s.u'),
            ]);
    }

    public function begin(Profile $profile, string $jobId, int $delivery, string $handler, string $protection, ?string $runId, CarbonInterface $readyAt): RefreshAttempt
    {
        return $profile->attempts()->create([
            'job_uuid' => $jobId,
            'attempt' => $delivery,
            'upstream_attempt' => ((int) RefreshAttempt::where('job_uuid', $jobId)->max('upstream_attempt')) + 1,
            'handler' => $handler,
            'outcome' => RefreshOutcome::Running->value,
            'protection' => $protection,
            'run_id' => $runId,
            'ready_at' => $readyAt,
            'started_at' => now(),
        ]);
    }

    /**
     * Close a running attempt. `delay_ms` (when the job is put back) also fixes the time it will be ready again.
     *
     * @param  array<string, mixed>  $values  outcome, failure_reason, failure_class, decision, delay_ms, revisions, http and rate-limit values
     */
    public function finish(RefreshAttempt $attempt, array $values): void
    {
        $delayMs = (int) ($values['delay_ms'] ?? 0);
        $backInQueue = in_array($values['decision'] ?? null, [AttemptDecision::Retry->value, AttemptDecision::Release->value], true);

        $attempt->forceFill($values)->forceFill([
            'finished_at' => now(),
            'next_ready_at' => $backInQueue ? now()->addMilliseconds($delayMs) : null,
        ])->save();
    }

    /** A delivery that made no request: the job was put back for $delaySeconds because of $reason. */
    public function hold(Profile $profile, string $jobId, int $delivery, string $handler, string $protection, ?string $runId, CarbonInterface $readyAt, string $reason, int $delaySeconds): RefreshAttempt
    {
        return $profile->attempts()->create([
            'job_uuid' => $jobId,
            'attempt' => $delivery,
            'handler' => $handler,
            'outcome' => RefreshOutcome::Held->value,
            'decision' => AttemptDecision::Hold->value,
            'held_reason' => $reason,
            'delay_ms' => $delaySeconds * 1000,
            'protection' => $protection,
            'run_id' => $runId,
            'ready_at' => $readyAt,
            'started_at' => now(),
            'finished_at' => now(),
            'next_ready_at' => now()->addSeconds($delaySeconds),
        ]);
    }

    public function temporaryFailures(string $jobId): int
    {
        return RefreshAttempt::where('job_uuid', $jobId)->where('failure_class', FailureClass::Temporary->value)->count();
    }

    public function rateLimitReleases(string $jobId): int
    {
        return RefreshAttempt::where('job_uuid', $jobId)
            ->where('failure_class', FailureClass::RateLimited->value)
            ->where('decision', AttemptDecision::Release->value)
            ->count();
    }

    /**
     * When this delivery became ready to run: the dispatch time for the first one, afterwards the time the last
     * delivery put the job back for. After a lost attempt nothing was scheduled (the queue redelivered it after its
     * own delay), so it counts as ready the moment it arrives.
     */
    public function readyAt(string $jobId, CarbonInterface $dispatchedAt): CarbonInterface
    {
        $last = RefreshAttempt::where('job_uuid', $jobId)->orderByDesc('id')->first();

        return $last === null ? $dispatchedAt : ($last->next_ready_at ?? now());
    }

    /** Mark the newest lost attempt of this job as the one that ended it. */
    public function giveUpOnLastAttempt(string $jobId): void
    {
        RefreshAttempt::where('job_uuid', $jobId)->orderByDesc('id')->limit(1)->update(['decision' => AttemptDecision::GiveUp->value]);
    }

    /** When the job became ready to run again after its last delivery, or null if it never has a row. */
    public function nextReadyAt(string $jobId): ?CarbonInterface
    {
        return RefreshAttempt::where('job_uuid', $jobId)->orderByDesc('id')->value('next_ready_at');
    }
}
