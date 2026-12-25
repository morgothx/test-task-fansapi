<?php

namespace App\Console\Commands;

use App\Profiles\TrackProfile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:track {account} {username}')]
#[Description('Start tracking a profile (safe to run twice: an existing profile is kept as it is)')]
class TrackProfileCommand extends Command
{
    public function handle(TrackProfile $tracker): int
    {
        $account = (string) $this->argument('account');
        $username = (string) $this->argument('username');

        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $account) !== 1 || preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $username) !== 1) {
            $this->error('The account may have letters, digits, "_" and "-"; the username letters, digits and "_"; both 1 to 64 characters.');

            return self::FAILURE;
        }

        $this->info($tracker->track($account, $username)
            ? "Tracking {$username}: created."
            : "{$username} is already tracked: kept as it is.");

        return self::SUCCESS;
    }
}
