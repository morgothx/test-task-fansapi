<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Refresh\FailureReason;
use App\Refresh\ProfileWriter;
use App\Refresh\RefreshAttemptFailed;
use App\Refresh\RefreshOutcome;
use App\Refresh\RefreshResult;
use App\Refresh\ResponseHandler;
use App\Upstream\NoUpstreamResponse;
use App\Upstream\ProfileUpstream;
use App\Upstream\UpstreamResponse;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One refresh attempt for one profile. A COMPLETED job proves nothing about the data:
 * what the handler wrote, and the attempt row, are the only evidence.
 */
class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Single attempt in this spec: retries and backoff are spec 4. */
    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public int $profileId)
    {
        $this->timeout = config('fansapi.job_timeout');
    }

    public function handle(ProfileUpstream $upstream, ResponseHandler $handler, ProfileWriter $writer): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $jobId = $this->job?->uuid() ?? (string) Str::uuid();
        $attempt = $this->job?->attempts() ?? 1;

        // withContext lives as long as the PROCESS: a worker would leak this job's context
        // into the next job unless it is cleared in `finally`.
        Log::withContext([
            'account' => $profile->account,
            'profile' => $profile->username,
            'job_id' => $jobId,
            'attempt' => $attempt,
        ]);

        try {
            $profile->forceFill(['last_attempt_at' => now()])->save();

            try {
                $response = $upstream->fetch($profile->account, $profile->username);
            } catch (NoUpstreamResponse) {
                // A timeout is an UNKNOWN outcome, never a success.
                Log::warning('upstream attempt finished without a response', ['outcome' => 'unknown']);
                $this->recordAndFinish($profile, $writer, $handler, RefreshResult::failed(FailureReason::NoResponse), null, $jobId, $attempt);

                return;
            }

            Log::info('upstream attempt finished', [
                'outcome' => 'response',
                'http_status' => $response->status,
                'rate_limit_limit' => $this->intHeader($response, 'x-rate-limit-limit-minute'),
                'rate_limit_remaining' => $this->intHeader($response, 'x-rate-limit-remaining-minute'),
                'body_bytes' => strlen($response->body), // size only: bodies are never logged
            ]);

            $this->recordAndFinish($profile, $writer, $handler, $handler->handle($profile, $response), $response, $jobId, $attempt);
        } finally {
            Log::withoutContext();
        }
    }

    /**
     * Records the attempt row and the log line. A failed result also writes the failure fields and ends
     * the job as failed; every other result lets the job complete (a discarded older revision is neither
     * a success nor a failure). Only fixed codes and revisions are logged, never body content.
     */
    private function recordAndFinish(Profile $profile, ProfileWriter $writer, ResponseHandler $handler, RefreshResult $result, ?UpstreamResponse $response, string $jobId, int $attempt): void
    {
        $profile->attempts()->create($this->attemptRow($jobId, $attempt, $handler, $result, $response));

        $context = [
            'outcome' => $result->outcome->value,
            'handler' => $handler::class,
            'reason' => $result->reason,
            'incoming_revision' => $result->incomingRevision,
            'stored_revision' => $result->storedRevision,
        ];

        if ($result->isFailure()) {
            $writer->recordFailure($profile, $result->reason);
            Log::warning('refresh failed', $context);

            throw new RefreshAttemptFailed($result->reason);
        }

        match ($result->outcome) {
            RefreshOutcome::DiscardedOlder => Log::warning('refresh discarded an older revision', $context),
            default => Log::info('refresh recorded', $context),
        };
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
        return (int) config('fansapi.unique_lock_seconds');
    }

    private function intHeader(UpstreamResponse $response, string $name): ?int
    {
        $value = $response->header($name);

        return $value === null ? null : (int) $value;
    }

    /** @return array<string, mixed> */
    private function attemptRow(string $jobId, int $attempt, ResponseHandler $handler, RefreshResult $result, ?UpstreamResponse $response): array
    {
        return [
            'job_uuid' => $jobId,
            'attempt' => $attempt,
            'handler' => $handler::class,
            'outcome' => $result->outcome->value,
            'failure_reason' => $result->reason,
            'incoming_revision' => $result->incomingRevision,
            'stored_revision' => $result->storedRevision,
            'http_status' => $response?->status,
            'rate_limit_limit' => $response ? $this->intHeader($response, 'x-rate-limit-limit-minute') : null,
            'rate_limit_remaining' => $response ? $this->intHeader($response, 'x-rate-limit-remaining-minute') : null,
        ];
    }
}
