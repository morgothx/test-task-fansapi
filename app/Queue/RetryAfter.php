<?php

namespace App\Queue;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Reads a Retry-After header: whole seconds, or an HTTP date turned into the seconds left until it.
 * Anything else (absent, empty, negative, fractional, text) is not usable and gives null.
 */
class RetryAfter
{
    private const LARGEST = 999999999;

    public function seconds(?string $header): ?int
    {
        $value = trim((string) $header);

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return strlen($value) > 9 ? self::LARGEST : (int) $value;
        }

        $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));

        if ($date === false || DateTimeImmutable::getLastErrors() !== false && DateTimeImmutable::getLastErrors()['warning_count'] > 0) {
            return null;
        }

        return max(0, min(self::LARGEST, $date->getTimestamp() - now()->getTimestamp()));
    }
}
