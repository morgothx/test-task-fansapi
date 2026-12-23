<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Refresh\ResponseHandler;
use App\Upstream\NoUpstreamResponse;
use App\Upstream\ProfileUpstream;
use App\Upstream\UpstreamResponse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One refresh attempt for one profile. A COMPLETED job proves nothing about the data:
 * what the handler wrote, and the attempt row, are the only evidence.
 */
class RefreshProfileJob implements ShouldQueue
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

    public function handle(ProfileUpstream $upstream, ResponseHandler $handler): void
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
            } catch (NoUpstreamResponse $e) {
                // A timeout is an UNKNOWN outcome, never a success.
                Log::warning('upstream attempt finished without a response', ['outcome' => 'unknown']);
                $profile->attempts()->create($this->attemptRow($jobId, $attempt, $handler, 'no_response', null));

                throw $e;
            }

            Log::info('upstream attempt finished', [
                'outcome' => 'response',
                'http_status' => $response->status,
                'rate_limit_limit' => $this->intHeader($response, 'x-rate-limit-limit-minute'),
                'rate_limit_remaining' => $this->intHeader($response, 'x-rate-limit-remaining-minute'),
                'body_bytes' => strlen($response->body), // size only: bodies are never logged
            ]);

            $handler->handle($profile, $response);

            $profile->attempts()->create($this->attemptRow($jobId, $attempt, $handler, 'marked_success', $response));
            Log::info('refresh recorded', ['outcome' => 'marked_success', 'handler' => $handler::class]);
        } finally {
            Log::withoutContext();
        }
    }

    private function intHeader(UpstreamResponse $response, string $name): ?int
    {
        $value = $response->header($name);

        return $value === null ? null : (int) $value;
    }

    /** @return array<string, mixed> */
    private function attemptRow(string $jobId, int $attempt, ResponseHandler $handler, string $outcome, ?UpstreamResponse $response): array
    {
        return [
            'job_uuid' => $jobId,
            'attempt' => $attempt,
            'handler' => $handler::class,
            'outcome' => $outcome,
            'http_status' => $response?->status,
            'rate_limit_limit' => $response ? $this->intHeader($response, 'x-rate-limit-limit-minute') : null,
            'rate_limit_remaining' => $response ? $this->intHeader($response, 'x-rate-limit-remaining-minute') : null,
        ];
    }
}
