<?php

namespace App\Refresh;

/** A validated response: the two values the write depends on, plus the whitelisted public fields. */
final readonly class ParsedProfile
{
    /** @param array<string, int|string> $details */
    public function __construct(
        public int $likes,
        public int $revision,
        public array $details = [],
    ) {}
}
