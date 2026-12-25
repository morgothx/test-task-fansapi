<?php

use App\Console\Commands\IncidentBaseline;
use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => 'safe', 'fansapi.queue.protection' => 'off']);
    app(ScenarioStore::class)->reset();
    fakeUpstreamTransport();
});

function demoProfile(): Profile
{
    return Profile::where('username', IncidentBaseline::USERNAME)->sole();
}

it('refuses to run when the simulated upstream is switched off', function () {
    config(['fansapi.fake_upstream.enabled' => false]);

    $this->artisan('demo', ['case' => 'new_format'])
        ->expectsOutputToContain('FANSAPI_FAKE_UPSTREAM')
        ->assertFailed();

    expect(Profile::count())->toBe(0);
});

it('lists the cases and the active switches when no case is given', function () {
    $this->artisan('demo')
        ->expectsOutputToContain('handler: safe')
        ->expectsOutputToContain('protection: off')
        ->expectsOutputToContain('new_format')
        ->expectsOutputToContain('recovery')
        ->assertSuccessful();
});

it('rejects an unknown case and says which ones exist', function () {
    $this->artisan('demo', ['case' => 'nope'])
        ->expectsOutputToContain('Unknown case')
        ->expectsOutputToContain('older_revision')
        ->assertFailed();
});

it('shows the damage when the broken handler turns a new-format answer into zero likes', function () {
    config(['fansapi.handler' => 'broken']);

    $this->artisan('demo', ['case' => 'new_format'])
        ->expectsOutputToContain('120000 -> 0')
        ->expectsOutputToContain('DAMAGE')
        ->assertSuccessful();

    expect(demoProfile()->likes)->toBe(0);
});

it('applies the new-format answer with the correct handler and reports no damage', function () {
    $this->artisan('demo', ['case' => 'new_format'])
        ->expectsOutputToContain('120000 -> 121000')
        ->expectsOutputToContain('applied')
        ->doesntExpectOutputToContain('DAMAGE')
        ->assertSuccessful();

    expect(demoProfile()->only(['likes', 'revision']))->toBe(['likes' => 121000, 'revision' => 11]);
});

it('runs two refreshes for older_revision and shows the late one being discarded', function () {
    $this->artisan('demo', ['case' => 'older_revision'])
        ->expectsOutputToContain('discarded_older')
        ->doesntExpectOutputToContain('DAMAGE')
        ->assertSuccessful();

    expect(demoProfile()->revision)->toBe(11);
});

it('shows the revision going backwards as damage with the broken handler', function () {
    config(['fansapi.handler' => 'broken']);

    $this->artisan('demo', ['case' => 'older_revision'])->expectsOutputToContain('DAMAGE')->assertSuccessful();

    expect(demoProfile()->revision)->toBeLessThan(11);
});

it('rejects an unknown protection value before changing anything', function () {
    $this->artisan('demo', ['case' => 'new_format', '--protection' => 'maybe'])->assertFailed();

    expect(Profile::count())->toBe(0);
});

it('dispatches the job with the requested protection mode', function () {
    $this->artisan('demo', ['case' => 'new_format', '--protection' => 'on'])->assertSuccessful();

    expect(demoProfile()->attempts()->sole()->protection)->toBe('on');
});

it('resets to the baseline data and a clean simulator', function () {
    app(ScenarioStore::class)->set('acct_demo', Scenario::RateLimited);

    $this->artisan('demo', ['case' => 'reset'])->assertSuccessful();

    expect(demoProfile()->only(['likes', 'revision']))->toBe(['likes' => 120000, 'revision' => 10]);
    expect(app(ScenarioStore::class)->get('acct_demo'))->toBe(Scenario::OldFormat);
});
