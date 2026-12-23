<?php

namespace App\Console\Commands;

use App\FakeUpstream\ScenarioStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('upstream:reset')]
#[Description('Clear all simulated upstream state (scenarios, sequence positions, rate counters)')]
class UpstreamReset extends Command
{
    public function handle(ScenarioStore $store): int
    {
        $store->reset();
        $this->info('Simulated upstream state cleared.');

        return self::SUCCESS;
    }
}
