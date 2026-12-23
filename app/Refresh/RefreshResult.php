<?php

namespace App\Refresh;

/** What a handler reports back to the job: the outcome, why it failed (if it did) and the revisions involved. */
final readonly class RefreshResult
{
    private function __construct(
        public RefreshOutcome $outcome,
        public ?string $reason = null,
        public ?int $incomingRevision = null,
        public ?int $storedRevision = null,
    ) {}

    public static function markedSuccess(): self
    {
        return new self(RefreshOutcome::MarkedSuccess);
    }

    public static function applied(int $incomingRevision, ?int $storedRevision): self
    {
        return new self(RefreshOutcome::Applied, null, $incomingRevision, $storedRevision);
    }

    public static function confirmed(int $revision): self
    {
        return new self(RefreshOutcome::Confirmed, null, $revision, $revision);
    }

    public static function discardedOlder(int $incomingRevision, int $storedRevision): self
    {
        return new self(RefreshOutcome::DiscardedOlder, null, $incomingRevision, $storedRevision);
    }

    public static function failed(string $reason): self
    {
        return new self(RefreshOutcome::Failed, $reason);
    }

    public function isFailure(): bool
    {
        return $this->outcome === RefreshOutcome::Failed;
    }
}
