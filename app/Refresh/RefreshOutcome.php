<?php

namespace App\Refresh;

/** What one refresh attempt did to the stored profile. Stored on the attempt row. */
enum RefreshOutcome: string
{
    /** Broken handler only: it marks every response as a success without looking at it. */
    case MarkedSuccess = 'marked_success';
    case Applied = 'applied';
    case Confirmed = 'confirmed';
    case DiscardedOlder = 'discarded_older';
    case Failed = 'failed';

    /** Queue protection: an attempt that has started and not finished. A row still in this state when the job comes back is a lost attempt. */
    case Running = 'running';

    /** Queue protection: the job was put back without calling the upstream (account cooling, account limit, profile busy). */
    case Held = 'held';
}
