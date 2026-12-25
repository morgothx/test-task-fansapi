<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresFakeUpstream;
use App\FakeUpstream\ScenarioStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('upstream:reset')]
#[Description('Clear all simulated upstream state (scenarios, sequence positions, rate counters)')]
class UpstreamReset extends Command
{
    use RequiresFakeUpstream;

    public function handle(ScenarioStore $store): int
    {
        if ($this->fakeUpstreamIsOff()) {
            return self::FAILURE;
        }

        $store->reset();
        $this->info('Simulated upstream state cleared.');

        return self::SUCCESS;
    }
}
