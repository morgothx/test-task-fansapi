<?php

namespace App\Queue;

use InvalidArgumentException;

/** Whether the queue protections (retries, holds, account isolation) are on. Independent from the handler setting. */
class QueueProtection
{
    /** @return 'on'|'off' */
    public function mode(): string
    {
        $value = config('fansapi.queue.protection') ?? 'on';

        return match ($value) {
            'on', 'off' => $value,
            default => throw new InvalidArgumentException(
                'Unknown FANSAPI_QUEUE_PROTECTION "'.(is_scalar($value) ? $value : gettype($value)).'": use "on" or "off".'
            ),
        };
    }

    public function isOn(): bool
    {
        return $this->mode() === 'on';
    }
}
