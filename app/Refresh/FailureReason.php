<?php

namespace App\Refresh;

/**
 * Fixed reason codes. They describe WHY an attempt failed and never carry response content.
 * Spec 4 builds its retry decisions on these codes.
 */
final class FailureReason
{
    public const NoResponse = 'no_response';

    public const AccountNotFound = 'account_not_found';

    public const ResponseTooLarge = 'response_too_large';

    public const InvalidNotObject = 'invalid:not_object';

    public const InvalidMissingLikes = 'invalid:missing_likes';

    public const InvalidLikes = 'invalid:likes';

    public const InvalidConflictingLikes = 'invalid:conflicting_likes';

    public const InvalidRevision = 'invalid:revision';

    /** The worker stopped or lost the attempt (timeout kill, crash): the outcome is unknown, never a success. */
    public const AttemptLost = 'attempt_lost';

    /** The job was pending for longer than the budgets allow. */
    public const PendingTimeExceeded = 'pending_time_exceeded';

    /** The upstream kept answering 429 until the rate-limit release budget was spent. */
    public const RateLimitExhausted = 'rate_limit_exhausted';

    /** An exception nobody planned for (a bug, a database that is down): the outcome is unknown. */
    public const UnexpectedError = 'unexpected_error';

    public static function http(int $status): string
    {
        return 'http_'.$status;
    }
}
