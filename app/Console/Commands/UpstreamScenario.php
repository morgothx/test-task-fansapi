<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresFakeUpstream;
use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('upstream:scenario {account : Account id, e.g. acct_demo} {scenario : old_format|new_format|rate_limited|server_error|slow|older_revision|account_not_found}')]
#[Description('Set the simulated upstream scenario for an account')]
class UpstreamScenario extends Command
{
    use RequiresFakeUpstream;

    public function handle(ScenarioStore $store): int
    {
        if ($this->fakeUpstreamIsOff()) {
            return self::FAILURE;
        }

        $scenario = Scenario::tryFrom($this->argument('scenario'));
        if ($scenario === null) {
            $this->error('Unknown scenario. Valid: '.implode(', ', array_column(Scenario::cases(), 'value')));

            return self::FAILURE;
        }

        $store->set($this->argument('account'), $scenario);
        $this->info("{$this->argument('account')} -> {$scenario->value}");

        return self::SUCCESS;
    }
}
