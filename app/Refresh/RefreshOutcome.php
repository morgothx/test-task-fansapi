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
}
