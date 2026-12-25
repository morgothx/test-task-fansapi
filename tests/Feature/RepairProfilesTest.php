<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

/*
 | The broken handler does not only zero the likes of a profile in the new format: it also stores the NEW revision.
 | A correct refresh then sees the same revision and only confirms it, so the damage stays. `profiles:repair` puts
 | the revision back to the last one the correct handler applied (or to none) and queues a fresh refresh.
 | The queue is the sync driver in tests, so a dispatched refresh runs at once.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.queue.protection' => 'off', 'fansapi.handler' => 'broken']);
    app(ScenarioStore::class)->reset();
    fakeUpstreamTransport();
    $this->profile = Profile::factory()->create([
        'account' => 'acct_demo', 'username' => 'madison420ivy', 'likes' => 120000, 'revision' => 10,
    ]);
    $this->since = now()->subMinute()->toDateTimeString();
});

function refreshWith(string $handler, Scenario $scenario, Profile $profile): Profile
{
    config(['fansapi.handler' => $handler]);
    app(ScenarioStore::class)->set($profile->account, $scenario);
    RefreshProfileJob::dispatchSync($profile->id);

    return $profile->fresh();
}

it('shows why a repair is needed: a correct refresh after the damage only confirms it', function () {
    refreshWith('broken', Scenario::NewFormat, $this->profile);

    $after = refreshWith('safe', Scenario::NewFormat, $this->profile);

    expect($after->likes)->toBe(0)
        ->and($after->revision)->toBe(11)
        ->and($after->attempts()->latest('id')->first()->outcome)->toBe('confirmed');
});

it('repairs a profile damaged by the new format: revision cleared, fresh refresh, correct data', function () {
    refreshWith('broken', Scenario::NewFormat, $this->profile);
    config(['fansapi.handler' => 'safe']);

    $this->artisan('profiles:repair', ['--since' => $this->since])->assertSuccessful();

    $repaired = $this->profile->fresh();
    expect($repaired->likes)->toBe(121000)
        ->and($repaired->revision)->toBe(11)
        ->and($repaired->attempts()->latest('id')->first()->outcome)->toBe('applied');
});

it('puts the revision back to the last one the correct handler applied, not to none', function () {
    $this->profile->update(['likes' => null, 'revision' => null]);
    app(ScenarioStore::class)->set('acct_demo', Scenario::OldFormat);
    refreshWith('safe', Scenario::OldFormat, $this->profile);                  // applied, revision 10
    refreshWith('broken', Scenario::NewFormat, $this->profile);                // 0 likes, revision 11
    Queue::fake();

    $this->artisan('profiles:repair', ['--since' => $this->since])->assertSuccessful();

    expect($this->profile->fresh()->revision)->toBe(10);
    Queue::assertPushed(RefreshProfileJob::class, fn ($job) => $job->profileId === $this->profile->id);
});

it('leaves the revision alone when the damaging response carried none (a 429 or a 500)', function () {
    refreshWith('broken', Scenario::RateLimited, $this->profile);              // likes 0, revision stays 10
    Queue::fake();

    $this->artisan('profiles:repair', ['--since' => $this->since])->assertSuccessful();

    expect($this->profile->fresh()->revision)->toBe(10);
    Queue::assertPushed(RefreshProfileJob::class);
});

it('with --dry-run lists the profiles and changes and queues nothing', function () {
    refreshWith('broken', Scenario::NewFormat, $this->profile);
    Queue::fake();

    $this->artisan('profiles:repair', ['--since' => $this->since, '--dry-run' => true])
        ->expectsOutputToContain('madison420ivy')
        ->expectsOutputToContain('dry run')
        ->assertSuccessful();

    expect($this->profile->fresh()->revision)->toBe(11)
        ->and($this->profile->fresh()->likes)->toBe(0);
    Queue::assertNothingPushed();
});

it('does not touch a profile whose last change came from a correct refresh', function () {
    refreshWith('safe', Scenario::NewFormat, $this->profile);                  // applied: 121000 / 11
    Queue::fake();

    $this->artisan('profiles:repair', ['--since' => $this->since])->assertSuccessful();

    expect($this->profile->fresh()->revision)->toBe(11)
        ->and($this->profile->fresh()->likes)->toBe(121000);
    Queue::assertNothingPushed();
});

it('does not touch damage older than --since', function () {
    refreshWith('broken', Scenario::NewFormat, $this->profile);
    Queue::fake();

    $this->artisan('profiles:repair', ['--since' => now()->addMinute()->toDateTimeString()])->assertSuccessful();

    expect($this->profile->fresh()->revision)->toBe(11);
    Queue::assertNothingPushed();
});

it('needs --since: it will not guess where the incident began', function () {
    $this->artisan('profiles:repair')->expectsOutputToContain('--since')->assertFailed();
    $this->artisan('profiles:repair', ['--since' => 'not a date'])->expectsOutputToContain('--since')->assertFailed();
});

it('with --account repairs that account only, so a repair can start with one account', function () {
    $other = Profile::factory()->create(['account' => 'acct_other', 'username' => 'other_creator', 'likes' => 50000, 'revision' => 10]);
    refreshWith('broken', Scenario::NewFormat, $this->profile);
    refreshWith('broken', Scenario::RateLimited, $other);
    Queue::fake();

    $this->artisan('profiles:repair', ['--since' => $this->since, '--account' => 'acct_demo'])->assertSuccessful();

    expect($this->profile->fresh()->revision)->toBeNull()
        ->and($other->fresh()->likes)->toBe(0)
        ->and($other->fresh()->refresh_queued_at)->toBeNull();
    Queue::assertPushed(RefreshProfileJob::class, 1);
    Queue::assertPushed(RefreshProfileJob::class, fn ($job) => $job->profileId === $this->profile->id);
});

it('with --account and --dry-run lists only that account and changes nothing', function () {
    $other = Profile::factory()->create(['account' => 'acct_other', 'username' => 'other_creator', 'likes' => 50000, 'revision' => 10]);
    refreshWith('broken', Scenario::NewFormat, $this->profile);
    refreshWith('broken', Scenario::RateLimited, $other);
    Queue::fake();

    $this->artisan('profiles:repair', ['--since' => $this->since, '--account' => 'acct_other', '--dry-run' => true])
        ->expectsOutputToContain('other_creator')
        ->doesntExpectOutputToContain('madison420ivy')
        ->expectsOutputToContain('1 profile(s) would be repaired')
        ->assertSuccessful();

    expect($other->fresh()->likes)->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses an --account that is not shaped like an account', function () {
    $this->artisan('profiles:repair', ['--since' => $this->since, '--account' => 'acct demo; drop'])
        ->expectsOutputToContain('--account')
        ->assertFailed();
});
