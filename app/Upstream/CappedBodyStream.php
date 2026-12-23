<?php

namespace App\Upstream;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * Sink for the HTTP client: accepts at most $limit bytes. The write that would pass the limit is refused,
 * which makes cURL abort the transfer, so an oversized body is never downloaded or held in memory.
 */
final class CappedBodyStream implements StreamInterface
{
    use StreamDecoratorTrait;

    public bool $exceeded = false;

    public function __construct(private StreamInterface $stream, private readonly int $limit) {}

    /** Called once the headers are known: a declared length over the limit refuses the very first write. */
    public function refuseBody(): void
    {
        $this->exceeded = true;
    }

    public function write(string $string): int
    {
        if ($this->exceeded || ($this->stream->getSize() ?? 0) + strlen($string) > $this->limit) {
            $this->exceeded = true;

            return 0;
        }

        return $this->stream->write($string);
    }
}
