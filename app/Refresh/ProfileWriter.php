<?php

namespace App\Refresh;

use App\Models\Profile;
use Illuminate\Database\Eloquent\Builder;

/**
 * The only code that changes `likes` and `revision`.
 *
 * The decision "is this response newer?" is made INSIDE the UPDATE (its WHERE clause), never from a value
 * read earlier. PostgreSQL makes a concurrent UPDATE wait for the row lock and re-check the WHERE against
 * the committed row, so whichever order responses arrive in, only a higher revision can win.
 */
class ProfileWriter
{
    public function applyIfNewer(Profile $profile, ParsedProfile $parsed): RefreshResult
    {
        $now = now();
        $storedBefore = $profile->revision;

        $applied = Profile::query()
            ->whereKey($profile->getKey())
            ->where(fn (Builder $q) => $q->whereNull('revision')->orWhere('revision', '<', $parsed->revision))
            ->update([
                'likes' => $parsed->likes,
                'revision' => $parsed->revision,
                'details' => $parsed->details === [] ? null : json_encode($parsed->details),
                'last_success_at' => $now,
                'updated_at' => $now,
            ]);

        if ($applied === 1) {
            return RefreshResult::applied($parsed->revision, $storedBefore);
        }

        // Not newer. Equal revision = the stored data is confirmed current; lower = a stale response.
        $confirmed = Profile::query()
            ->whereKey($profile->getKey())
            ->where('revision', $parsed->revision)
            ->update(['last_success_at' => $now, 'updated_at' => $now]);

        if ($confirmed === 1) {
            return RefreshResult::confirmed($parsed->revision);
        }

        $stored = Profile::query()->whereKey($profile->getKey())->value('revision');

        return RefreshResult::discardedOlder($parsed->revision, (int) $stored);
    }

    /** Touches the failure fields only: stored data and the last success time stay as they were. */
    public function recordFailure(Profile $profile, string $reason): void
    {
        $now = now();

        Profile::query()->whereKey($profile->getKey())->update([
            'last_failure_at' => $now,
            'last_failure_reason' => $reason,
            'updated_at' => $now,
        ]);
    }
}
