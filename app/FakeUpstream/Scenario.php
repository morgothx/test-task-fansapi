<?php

namespace App\FakeUpstream;

enum Scenario: string
{
    case OldFormat = 'old_format';
    case NewFormat = 'new_format';
    case RateLimited = 'rate_limited';
    case RateLimitedRetryAfter = 'rate_limited_retry_after';
    case ServerError = 'server_error';
    case Slow = 'slow';
    case OlderRevision = 'older_revision';
    case AccountNotFound = 'account_not_found';
}
