<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Profiles\DueProfiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:dispatch-due')]
#[Description('Queue a refresh for every profile that is due. A profile that already has a pending refresh is not queued again.')]
class DispatchDueProfiles extends Command
{
    public function handle(DueProfiles $due): int
    {
        $count = 0;

        // chunkById keeps memory flat however many profiles are due. The unique job lock drops a
        // dispatch for a profile that is already queued or running.
        $due->query()->chunkById(500, function ($profiles) use (&$count) {
            // One UPDATE marks the whole chunk: the next scan leaves these profiles out while their jobs are pending.
            Profile::query()->whereKey($profiles->modelKeys())->update(['refresh_queued_at' => now()]);

            $profiles->each(function (Profile $profile) use (&$count) {
                RefreshProfileJob::dispatch($profile->id);
                $count++;
            });
        });

        $this->info("{$count} ".($count === 1 ? 'profile' : 'profiles').' due.');

        return self::SUCCESS;
    }
}
