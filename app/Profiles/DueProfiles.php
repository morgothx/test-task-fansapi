<?php

namespace App\Profiles;

use App\Models\Profile;
use App\Queue\RetryBudgets;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which profiles are due for a refresh, based on the LAST ATTEMPT (success or failure):
 * more than 100,000 likes every 24 h, everything else every 72 h (exactly 100,000 is "everything else"),
 * a profile never attempted is due at once. A profile the scheduler queued less than one unique-job lifetime ago
 * (`refresh_queued_at`) is left out: its refresh is already pending. If that job is lost the mark expires with the lock. A failing profile therefore waits for its next slot;
 * fast retries belong to the queue, not to the schedule.
 */
class DueProfiles
{
    /** @return Builder<Profile> */
    public function query(): Builder
    {
        $threshold = (int) config('fansapi.schedule.hot_threshold');
        $hotCutoff = now()->subHours((int) config('fansapi.schedule.hot_hours'));
        $coldCutoff = now()->subHours((int) config('fansapi.schedule.cold_hours'));

        $pendingSince = now()->subSeconds(app(RetryBudgets::class)->uniqueSeconds());

        return Profile::query()
            ->where(fn (Builder $q) => $q->whereNull('refresh_queued_at')->orWhere('refresh_queued_at', '<', $pendingSince))
            ->where(function (Builder $q) use ($threshold, $hotCutoff, $coldCutoff) {
                $q->whereNull('last_attempt_at')
                    ->orWhere(fn (Builder $hot) => $hot->where('likes', '>', $threshold)->where('last_attempt_at', '<', $hotCutoff))
                    ->orWhere(fn (Builder $cold) => $cold
                        ->where(fn (Builder $few) => $few->whereNull('likes')->orWhere('likes', '<=', $threshold))
                        ->where('last_attempt_at', '<', $coldCutoff));
            });
    }
}
