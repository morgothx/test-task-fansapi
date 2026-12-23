<?php

namespace App\Console\Commands;

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:refresh {username} {--scenario= : Set this scenario for the profile\'s account first}')]
#[Description('Queue a refresh of a profile (optionally setting the simulated upstream scenario for its account)')]
class RefreshProfile extends Command
{
    public function handle(ScenarioStore $store): int
    {
        $profile = Profile::where('username', $this->argument('username'))->first();
        if ($profile === null) {
            $this->error('Unknown profile. Create the baseline with: php artisan incident:baseline');

            return self::FAILURE;
        }

        if ($name = $this->option('scenario')) {
            $scenario = Scenario::tryFrom($name);
            if ($scenario === null) {
                $this->error('Unknown scenario. Valid: '.implode(', ', array_column(Scenario::cases(), 'value')));

                return self::FAILURE;
            }
            $store->set($profile->account, $scenario);
        }

        RefreshProfileJob::dispatch($profile->id);
        $this->info("Queued refresh of {$profile->username} ({$profile->account}) with handler ".config('fansapi.handler'));

        return self::SUCCESS;
    }
}
