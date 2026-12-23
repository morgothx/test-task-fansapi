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
        $username = (string) $this->argument('username');

        $this->info($tracker->track((string) $this->argument('account'), $username)
            ? "Tracking {$username}: created."
            : "{$username} is already tracked: kept as it is.");

        return self::SUCCESS;
    }
}
