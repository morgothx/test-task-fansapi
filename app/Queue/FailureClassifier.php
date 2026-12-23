<?php

namespace App\Queue;

use App\Refresh\FailureReason;

/**
 * Maps the fixed failure reason codes of an attempt to a class. Anything not known to be worth another try is
 * permanent, so a new kind of failure never loops silently.
 */
class FailureClassifier
{
    public function classify(string $reason): FailureClass
    {
        if ($reason === FailureReason::NoResponse || $reason === FailureReason::AttemptLost) {
            return FailureClass::Temporary;
        }

        if (preg_match('/^http_(\d{3})$/', $reason, $match) === 1) {
            $status = (int) $match[1];

            return match (true) {
                $status === 429 => FailureClass::RateLimited,
                $status === 408, $status >= 500 && $status <= 599 => FailureClass::Temporary,
                default => FailureClass::Permanent,
            };
        }

        return FailureClass::Permanent;
    }
}
