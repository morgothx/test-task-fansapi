<?php

namespace App\Upstream;

/** What the upstream answered: status, lower-cased headers (first value) and raw body. */
final readonly class UpstreamResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        /** True when the body exceeded the size limit and was cut or not read at all. */
        public bool $truncated = false,
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
