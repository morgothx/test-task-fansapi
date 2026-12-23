<?php

namespace App\FakeUpstream;

final readonly class FakeResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {}
}
