<?php

namespace App\Refresh;

use RuntimeException;

/**
 * Thrown by the job after it has recorded a failed attempt, so the job ends as FAILED (and shows up
 * in failed_jobs) instead of "completed". The message is a fixed reason code, never response content.
 */
class RefreshAttemptFailed extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Refresh attempt failed: '.$reason);
    }
}
