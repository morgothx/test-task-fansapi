<?php

namespace App\Refresh;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * Thrown by the job after it has recorded a failed attempt, so the job ends as FAILED (and shows up
 * in failed_jobs) instead of "completed". The message is a fixed reason code, never response content.
 * It is an expected business outcome, already logged with its reason, so it is not reported as an application error.
 */
class RefreshAttemptFailed extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Refresh attempt failed: '.$reason);
    }
}
