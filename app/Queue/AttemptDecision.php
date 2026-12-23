<?php

namespace App\Queue;

/** What the queue does with a job after one attempt. Stored on the attempt row. */
enum AttemptDecision: string
{
    case Complete = 'complete';
    case Retry = 'retry';
    case Release = 'release';
    case GiveUp = 'give_up';
    case Hold = 'hold';
}
