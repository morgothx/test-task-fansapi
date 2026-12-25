<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Models\RefreshAttempt as AttemptRecord;
use App\Queue\AccountThrottle;
use App\Queue\AttemptDecision;
use App\Queue\AttemptRecorder;
use App\Queue\FailureClass;
use App\Queue\FailureClassifier;
use App\Queue\HoldWhileAccountCooling;
use App\Queue\LimitAccountConcurrency;
use App\Queue\QueueProtection;
use App\Queue\Randomness;
use App\Queue\RetryAfter;
use App\Queue\RetryBudgets;
use App\Queue\RetryPolicy;
use App\Queue\RunOneAttemptPerProfile;
use App\Refresh\FailureReason;
use App\Refresh\ProfileWriter;
use App\Refresh\RefreshAttemptFailed;
use App\Refresh\RefreshOutcome;
use App\Refresh\RefreshResult;
use App\Refresh\ResponseHandler;
use App\Upstream\NoUpstreamResponse;
use App\Upstream\ProfileUpstream;
use App\Upstream\UpstreamResponse;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One refresh attempt for one profile. A COMPLETED job proves nothing about the data:
 * what the handler wrote, and the attempt row, are the only evidence.
 */
class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** 0 = no limit on deliveries (the pending-time limit `retryUntil` ends the job); 1 with protection off. */
    public int $tries;

    /** With protection on a killed attempt is delivered again after `retry_after`; with it off it fails at once. */
    public bool $failOnTimeout;

    public int $timeout;

    /**
     * Unexpected exceptions (a bug, a database that is down) end the job at the third one. Deliberate put-backs
     * (`release()`) are not exceptions, so the retry policy's own budgets are not touched.
     */
    public int $maxExceptions = 3;

    /** 'on' or 'off': read once when the job is dispatched; the worker follows it for the whole life of this job. */
    public string $protection;

    /** When the job was dispatched: the start of its pending time and of its first wait. */
    public CarbonImmutable $dispatchedAt;

    private ?string $fallbackJobId = null;

    /** @param  string|null  $runId  set by the workload command so that its report reads only its own attempts */
    public function __construct(public int $profileId, public ?string $runId = null)
    {
        $this->timeout = config('fansapi.job_timeout');
        $this->protection = app(QueueProtection::class)->mode();
        $this->tries = $this->protection === 'on' ? 0 : 1;
        $this->failOnTimeout = $this->protection !== 'on';
        $this->dispatchedAt = CarbonImmutable::now();
    }

    /**
     * The hold middleware, in the order they run. Empty when protection is off (the mode of THIS job, fixed
     * when it was dispatched): the job then behaves as it did before queue protection existed.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if ($this->protection !== 'on') {
            return [];
        }

        return [new HoldWhileAccountCooling, new RunOneAttemptPerProfile, new LimitAccountConcurrency];
    }

    /**
     * Seconds to wait before the queue delivers the job again after an UNEXPECTED exception (the retry policy
     * sets its own delay for the failures it knows). Each step gets up to 20% more, so a crowd of failing jobs
     * does not come back all at once.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        $random = app(Randomness::class);

        return array_map(fn (int $seconds): int => (int) round($seconds + $random->between(0, $seconds * 0.2)), [5, 15, 30]);
    }

    /** The queue's id of this job; a fresh one only when it runs without a queue (dispatchSync). */
    public function jobId(): string
    {
        return $this->job?->uuid() ?? $this->fallbackJobId ??= (string) Str::uuid();
    }

    /** How many times the queue has delivered this job, this delivery included. */
    public function delivery(): int
    {
        return $this->job?->attempts() ?? 1;
    }

    public function handle(
        ProfileUpstream $upstream,
        ResponseHandler $handler,
        ProfileWriter $writer,
        AttemptRecorder $recorder,
        RetryPolicy $policy,
        FailureClassifier $classifier,
        RetryAfter $retryAfter,
        AccountThrottle $throttle,
    ): void {
        $profile = Profile::find($this->profileId);

        if ($profile === null) {
            // Not a failure and not worth a retry: the profile this job was for has been deleted.
            Log::warning('profile no longer exists, job dropped', ['profile_id' => $this->profileId, 'job_id' => $this->jobId()]);
            $this->delete();

            return;
        }

        $jobId = $this->jobId();

        // withContext lives as long as the PROCESS: a worker would leak this job's context
        // into the next job unless it is cleared in `finally`.
        Log::withContext([
            'account' => $profile->account,
            'profile' => $profile->username,
            'job_id' => $jobId,
            'attempt' => $this->delivery(),
        ]);

        try {
            if ($this->protection === 'on' && $recorder->closeLostAttempts($profile, $jobId) > 0) {
                Log::warning('an earlier attempt of this job was lost', ['reason' => FailureReason::AttemptLost]);

                if ($this->temporaryBudgetSpent($policy, $recorder, $jobId)) {
                    $recorder->giveUpOnLastAttempt($jobId);
                    $this->giveUp($profile, $writer, FailureReason::AttemptLost);
                }
            }

            $attempt = $recorder->begin($profile, $jobId, $this->delivery(), $handler::class, $this->protection, $this->runId, $recorder->readyAt($jobId, $this->dispatchedAt));
            $profile->forceFill(['last_attempt_at' => now()])->save();

            try {
                $response = $upstream->fetch($profile->account, $profile->username);
            } catch (NoUpstreamResponse) {
                // A timeout is an UNKNOWN outcome, never a success.
                Log::warning('upstream attempt finished without a response', ['outcome' => 'unknown']);
                $this->finishAttempt($profile, $attempt, RefreshResult::failed(FailureReason::NoResponse), null, $handler, $writer, $recorder, $policy, $classifier, $retryAfter, $throttle);

                return;
            }

            Log::info('upstream attempt finished', [
                'outcome' => 'response',
                'http_status' => $response->status,
                'rate_limit_limit' => $this->intHeader($response, 'x-rate-limit-limit-minute'),
                'rate_limit_remaining' => $this->intHeader($response, 'x-rate-limit-remaining-minute'),
                'body_bytes' => strlen($response->body), // size only: bodies are never logged
            ]);

            $this->finishAttempt($profile, $attempt, $handler->handle($profile, $response), $response, $handler, $writer, $recorder, $policy, $classifier, $retryAfter, $throttle);
        } catch (RefreshAttemptFailed $e) {
            throw $e; // a recorded, deliberate end: nothing to add
        } catch (Throwable $e) {
            $this->closeUnexpected($recorder, $profile, $jobId, $e);

            throw $e;
        } finally {
            Log::withoutContext();
        }
    }

    /**
     * An exception nobody planned for: close the attempt this delivery left "running" so it is not mistaken for a lost
     * worker, and log the exception CLASS only (a message can carry a query or a body). The caller rethrows it, and
     * the queue retries after `backoff()` until `maxExceptions`.
     */
    private function closeUnexpected(AttemptRecorder $recorder, Profile $profile, string $jobId, Throwable $e): void
    {
        try {
            $recorder->closeUnexpected($profile, $jobId);
        } catch (Throwable) {
            // The database may be the very thing that failed: the original exception is the one worth reporting.
        }

        Log::warning('unexpected error during a refresh attempt', ['reason' => FailureReason::UnexpectedError, 'exception' => $e::class]);
    }

    /**
     * Closes the attempt row and acts on the result. A success completes the job. A failure is classified and the
     * retry policy decides: put the job back (retry or release; a rate limit also cools the account) or give up
     * (write the failure fields, fail the job, throw). Only fixed codes and revisions are logged, never body content.
     */
    private function finishAttempt(Profile $profile, AttemptRecord $attempt, RefreshResult $result, ?UpstreamResponse $response, ResponseHandler $handler, ProfileWriter $writer, AttemptRecorder $recorder, RetryPolicy $policy, FailureClassifier $classifier, RetryAfter $retryAfter, AccountThrottle $throttle): void
    {
        $values = [
            'outcome' => $result->outcome->value,
            'failure_reason' => $result->reason,
            'incoming_revision' => $result->incomingRevision,
            'stored_revision' => $result->storedRevision,
            'http_status' => $response?->status,
            'rate_limit_limit' => $response ? $this->intHeader($response, 'x-rate-limit-limit-minute') : null,
            'rate_limit_remaining' => $response ? $this->intHeader($response, 'x-rate-limit-remaining-minute') : null,
        ];
        $context = [
            'outcome' => $result->outcome->value,
            'handler' => $handler::class,
            'reason' => $result->reason,
            'incoming_revision' => $result->incomingRevision,
            'stored_revision' => $result->storedRevision,
            'upstream_attempt' => $attempt->upstream_attempt,
        ];

        if (! $result->isFailure()) {
            $recorder->finish($attempt, $values + ['decision' => AttemptDecision::Complete->value]);

            match ($result->outcome) {
                RefreshOutcome::DiscardedOlder => Log::warning('refresh discarded an older revision', $context),
                default => Log::info('refresh recorded', $context),
            };

            return;
        }

        $class = $classifier->classify($result->reason);
        $decision = $policy->decide(
            $class,
            $result->reason,
            $response === null ? null : $retryAfter->seconds($response->header('Retry-After')),
            $recorder->temporaryFailures($this->jobId()) + ($class === FailureClass::Temporary ? 1 : 0),
            $recorder->rateLimitReleases($this->jobId()),
            $this->protection === 'on',
        );
        $reason = $decision->reason ?? $result->reason;
        $failure = $values + [
            'failure_class' => $class->value,
            'decision' => $decision->decision->value,
            'delay_ms' => $decision->delaySeconds * 1000,
        ];
        $failure['failure_reason'] = $reason;
        $context += ['failure_class' => $class->value, 'decision' => $decision->decision->value, 'delay_ms' => $decision->delaySeconds * 1000];
        $context['reason'] = $reason;

        $recorder->finish($attempt, $failure);
        $writer->recordFailure($profile, $reason);

        if ($decision->decision === AttemptDecision::GiveUp) {
            Log::warning('refresh failed', $context);
            $this->giveUp($profile, $writer, $reason, record: false);
        }

        if ($class === FailureClass::RateLimited) {
            $throttle->startCooling($profile->account, $decision->delaySeconds);
        }

        Log::warning('attempt put back', $context);

        if ($this->job === null || $this->job instanceof SyncJob) {
            // Without a real queue (dispatchSync, the sync driver) a released job is never delivered again:
            // surface the failure instead of dropping the job silently.
            throw new RefreshAttemptFailed($result->reason);
        }

        $this->release($decision->delaySeconds);
    }

    /** True when the temporary failures already recorded for this job use up the temporary budget. */
    private function temporaryBudgetSpent(RetryPolicy $policy, AttemptRecorder $recorder, string $jobId): bool
    {
        return $policy->decide(FailureClass::Temporary, FailureReason::AttemptLost, null, $recorder->temporaryFailures($jobId), 0, true)
            ->decision === AttemptDecision::GiveUp;
    }

    /**
     * The end of a job that cannot be saved: write the failure fields, tell the queue the job failed (a job with a
     * pending-time limit would otherwise be released again by the worker) and throw.
     *
     * @return never
     */
    private function giveUp(Profile $profile, ProfileWriter $writer, string $reason, bool $record = true): void
    {
        if ($record) {
            $writer->recordFailure($profile, $reason);
        }

        $failure = new RefreshAttemptFailed($reason);
        $this->fail($failure);

        throw $failure;
    }

    /**
     * The queue calls this after the job has failed for good. Most failures were already recorded by the job
     * itself (the last row says give_up); what remains is the queue ending a job that the job did not end:
     * its pending time ran out, or its last attempt was killed and never came back.
     */
    public function failed(Throwable $exception): void
    {
        $profile = Profile::find($this->profileId);
        // The queue gives this call the job (CallQueuedHandler::failed), so only THIS job's attempts are read: after
        // the unique lock expires another job of the same profile can have rows of its own. Without a job (a direct
        // call) the profile's latest attempt is used.
        $attempts = $profile?->attempts();
        if ($this->job !== null) {
            $attempts?->where('job_uuid', $this->jobId());
        }
        $last = $attempts?->latest('id')->first();

        // A give-up the job recorded itself (or its sync-driver echo) is already complete.
        if ($profile === null || $exception instanceof RefreshAttemptFailed || $last?->decision === AttemptDecision::GiveUp->value) {
            return;
        }

        $running = $last?->outcome === RefreshOutcome::Running->value;
        $reason = match (true) {
            ! $exception instanceof MaxAttemptsExceededException => FailureReason::UnexpectedError,
            $running => FailureReason::AttemptLost,
            default => FailureReason::PendingTimeExceeded,
        };

        if ($running) {
            $last->forceFill([
                'outcome' => RefreshOutcome::Failed->value, 'failure_reason' => $reason, 'failure_class' => FailureClass::Temporary->value,
                'decision' => AttemptDecision::GiveUp->value, 'finished_at' => now(),
            ])->save();
        } elseif ($reason === FailureReason::UnexpectedError && $last?->failure_reason === FailureReason::UnexpectedError) {
            $last->forceFill(['decision' => AttemptDecision::GiveUp->value])->save();
        } else {
            $profile->attempts()->create([
                'job_uuid' => $last?->job_uuid ?? $this->jobId(), 'attempt' => ($last?->attempt ?? 0) + 1, 'handler' => $last?->handler ?? 'unknown',
                'outcome' => RefreshOutcome::Failed->value, 'failure_reason' => $reason, 'decision' => AttemptDecision::GiveUp->value,
                'protection' => $this->protection, 'run_id' => $this->runId, 'finished_at' => now(),
            ]);
        }

        app(ProfileWriter::class)->recordFailure($profile, $reason);
        Log::warning('refresh failed', ['account' => $profile->account, 'profile' => $profile->username, 'reason' => $reason, 'decision' => AttemptDecision::GiveUp->value]);
    }

    /** The latest moment this job may still be pending; with protection off the queue's try limit applies instead. */
    public function retryUntil(): ?DateTimeInterface
    {
        return $this->protection === 'on'
            ? $this->dispatchedAt->addSeconds(app(RetryBudgets::class)->maxPendingSeconds())
            : null;
    }

    /** One queued or running refresh per profile. */
    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    /**
     * Lock lifetime. Without it the lock never expires (0 = no expiry), and a worker killed mid-job would
     * block its profile for ever. Longer than the job timeout plus the expected wait in the queue; a
     * duplicate that gets through after expiry is harmless because the write is conditional on the revision.
     */
    public function uniqueFor(): int
    {
        return app(RetryBudgets::class)->uniqueSeconds();
    }

    private function intHeader(UpstreamResponse $response, string $name): ?int
    {
        $value = $response->header($name);

        return $value === null ? null : (int) $value;
    }
}
