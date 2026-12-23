<?php

namespace App\Queue;

/** What a failed attempt asks of the queue: wait for the account, try again soon, or stop. */
enum FailureClass: string
{
    case RateLimited = 'rate_limited';
    case Temporary = 'temporary';
    case Permanent = 'permanent';
}
