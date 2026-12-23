<?php

namespace App\Queue;

/** The outcome of the retry policy: what to do, how long to wait, and (when giving up) the reason to record. */
final readonly class RetryDecision
{
    public function __construct(
        public AttemptDecision $decision,
        public int $delaySeconds,
        public ?string $reason = null,
    ) {}

    public static function giveUp(string $reason): self
    {
        return new self(AttemptDecision::GiveUp, 0, $reason);
    }
}
