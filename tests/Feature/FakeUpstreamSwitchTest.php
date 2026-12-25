<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => app(ScenarioStore::class)->reset());

it('answers 404 on a simulated upstream route while the simulator is switched off', function () {
    config(['fansapi.fake_upstream.enabled' => false]);
    app(ScenarioStore::class)->set('acct_a', Scenario::NewFormat);

    $this->getJson('/fake-upstream/acct_a/madison420ivy')->assertNotFound();
});

it('serves the simulated upstream route while the simulator is switched on', function () {
    config(['fansapi.fake_upstream.enabled' => true]);
    app(ScenarioStore::class)->set('acct_a', Scenario::NewFormat);

    $this->getJson('/fake-upstream/acct_a/madison420ivy')->assertOk()->assertJsonPath('profile.likes', 121000);
});
