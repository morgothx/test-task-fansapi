<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 | The demo, workload and incident commands rewrite profiles and the simulated upstream's state. They ship in the
 | production image, so every one of them must refuse to run unless the simulator is switched on.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.fake_upstream.enabled' => false]);
});

it('refuses to run, says why and touches nothing', function (string $command, array $arguments) {
    $this->artisan($command, $arguments)
        ->expectsOutputToContain('FANSAPI_FAKE_UPSTREAM')
        ->assertFailed();

    expect(Profile::count())->toBe(0);
})->with([
    'incident:baseline' => ['incident:baseline', []],
    'incident:replay' => ['incident:replay', []],
    'incident:reproduce' => ['incident:reproduce', ['--output' => 'storage/framework/testing-reproduce.md']],
    'workload:run' => ['workload:run', ['--output' => 'storage/framework/testing-workload']],
    'upstream:reset' => ['upstream:reset', []],
    'upstream:scenario' => ['upstream:scenario', ['account' => 'acct_demo', 'scenario' => 'new_format']],
]);

it('does not clear the simulator state when it is switched off', function () {
    $store = app(ScenarioStore::class);
    config(['fansapi.fake_upstream.enabled' => true]);
    $store->set('acct_demo', Scenario::NewFormat);
    config(['fansapi.fake_upstream.enabled' => false]);

    $this->artisan('upstream:reset')->assertFailed();

    expect($store->get('acct_demo'))->toBe(Scenario::NewFormat);
});

it('still runs when the simulator is switched on', function () {
    config(['fansapi.fake_upstream.enabled' => true]);

    $this->artisan('incident:baseline')->assertSuccessful();

    expect(Profile::count())->toBe(1);
});
