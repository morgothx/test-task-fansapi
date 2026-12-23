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

    public static function http(int $status): string
    {
        return 'http_'.$status;
    }
}
