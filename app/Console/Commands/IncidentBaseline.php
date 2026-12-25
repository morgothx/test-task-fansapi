<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresFakeUpstream;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('incident:baseline')]
#[Description('Create or reset madison420ivy to 120000 likes, revision 10, successfully refreshed')]
class IncidentBaseline extends Command
{
    use RequiresFakeUpstream;

    public const ACCOUNT = 'acct_demo';

    public const USERNAME = 'madison420ivy';

    public function handle(): int
    {
        if ($this->fakeUpstreamIsOff()) {
            return self::FAILURE;
        }

        $profile = Profile::updateOrCreate(
            ['username' => self::USERNAME],
            [
                'account' => self::ACCOUNT,
                'likes' => 120000,
                'revision' => 10,
                // Ten minutes ago, not now: a refresh in the same second would otherwise look like "unchanged".
                'last_attempt_at' => now()->subMinutes(10),
                'last_success_at' => now()->subMinutes(10),
                'refresh_queued_at' => null,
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
