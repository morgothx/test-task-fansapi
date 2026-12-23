<?php

namespace App\Queue;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Per-account cooling, shared by every worker through the cache. Holds only the account name and the time the
 * cooling ends: no credentials, no personal data. The entry outlives the cooling by a few minutes so that the
 * first caller after it can log the end once.
 */
class AccountThrottle
{
    private const KEEP_AFTER_END_SECONDS = 300;

    /** Cool the account for at least $seconds from now. An existing, longer cooling is kept. */
    public function startCooling(string $account, int $seconds): void
    {
        $until = max($this->now() + $seconds, (float) Cache::get($this->key($account), 0));

        Cache::put($this->key($account), $until, $seconds + self::KEEP_AFTER_END_SECONDS);

        Log::info('account cooling started', ['account' => $account, 'seconds' => $seconds]);
    }

    /** Whole seconds left (0 when the account is not cooling). The first call after the end logs it. */
    public function remainingSeconds(string $account): int
    {
        $until = Cache::get($this->key($account));

        if ($until === null) {
            return 0;
        }

        $left = (float) $until - $this->now();

        if ($left > 0) {
            return (int) ceil($left);
        }

        if (Cache::pull($this->key($account)) !== null) {
            Log::info('account cooling ended', ['account' => $account]);
        }

        return 0;
    }

    private function key(string $account): string
    {
        return 'fansapi:account-cooling:'.$account;
    }

    private function now(): float
    {
        return (float) now()->format('U.u');
    }
}
