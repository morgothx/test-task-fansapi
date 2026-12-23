<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('incident:baseline')]
#[Description('Create or reset madison420ivy to 120000 likes, revision 10, successfully refreshed')]
class IncidentBaseline extends Command
{
    public const ACCOUNT = 'acct_demo';

    public const USERNAME = 'madison420ivy';

    public function handle(): int
    {
        $profile = Profile::updateOrCreate(
            ['username' => self::USERNAME],
            [
                'account' => self::ACCOUNT,
                'likes' => 120000,
                'revision' => 10,
                'last_attempt_at' => now(),
                'last_success_at' => now(),
                'last_failure_at' => null,
                'last_failure_reason' => null,
                'details' => null,
            ],
        );
        $profile->attempts()->delete();

        $this->info("Baseline: {$profile->username} on {$profile->account} likes={$profile->likes} revision={$profile->revision}");

        return self::SUCCESS;
    }
}
