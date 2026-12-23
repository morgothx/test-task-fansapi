<?php

namespace App\Refresh;

use RuntimeException;

/** A response body that must not be stored. The message is a fixed reason code, never body content. */
class InvalidProfileResponse extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
