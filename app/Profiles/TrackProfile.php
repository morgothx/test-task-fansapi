<?php

namespace App\Profiles;

use App\Models\Profile;

/** Starts tracking a profile. Idempotent and race-free: the unique index on username decides, not a prior SELECT. */
class TrackProfile
{
    /** @return bool true when the profile was created, false when it already existed (left untouched) */
    public function track(string $account, string $username): bool
    {
        return Profile::query()->insertOrIgnore([
            'account' => $account,
            'username' => $username,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }
}
