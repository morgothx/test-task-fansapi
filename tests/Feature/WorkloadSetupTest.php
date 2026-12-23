<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Queue\AccountThrottle;
use App\Workload\WorkloadSetup;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::flushdb();
    Cache::flush();
});

it('creates both accounts at the known starting data', function () {
    $ids = app(WorkloadSetup::class)->prepare(3);

    expect($ids)->toHaveKeys(['acct_burst', 'acct_ok'])
        ->and($ids['acct_burst'])->toHaveCount(3)
        ->and(Profile::whereIn('id', [...$ids['acct_burst'], ...$ids['acct_ok']])->get()->map(fn ($p) => [$p->likes, $p->revision])->unique()->all())->toBe([[120000, 10]])
        ->and(Profile::where('username', 'workload_burst_01')->sole()->account)->toBe('acct_burst')
        ->and(Profile::where('username', 'workload_ok_03')->sole()->account)->toBe('acct_ok');
});

it('puts a profile that an earlier run damaged back to the baseline and forgets its failure and attempts', function () {
    app(WorkloadSetup::class)->prepare(1);
    $profile = Profile::where('username', 'workload_burst_01')->sole();
    $profile->update(['likes' => 0, 'revision' => 11, 'last_failure_reason' => 'http_429']);
    $profile->attempts()->create(['job_uuid' => 'old', 'attempt' => 1, 'handler' => 'x', 'outcome' => 'failed']);

    app(WorkloadSetup::class)->prepare(1);

    $fresh = $profile->fresh();
    expect([$fresh->likes, $fresh->revision, $fresh->last_failure_reason])->toBe([120000, 10, null])
        ->and($fresh->attempts()->count())->toBe(0);
});

it('clears the upstream scenarios and counters and the cooling, slots, run locks and unique locks left by an earlier run', function () {
    $store = app(ScenarioStore::class);
    $store->set('acct_burst', Scenario::ServerError);
    $store->recordResponse('acct_burst', 500);
    app(AccountThrottle::class)->startCooling('acct_burst', 120);
    $first = app(WorkloadSetup::class)->prepare(1);
    $id = $first['acct_burst'][0];
    Cache::lock('fansapi:profile-run:'.$id, 60)->get();
    Cache::lock(UniqueLock::getKey(new RefreshProfileJob($id)), 600)->get();
    Redis::set('fansapi:account-slot:acct_burst1', 'taken');

    app(WorkloadSetup::class)->prepare(1);

    expect($store->get('acct_burst'))->toBe(Scenario::OldFormat)
        ->and($store->responseCounts('acct_burst'))->toBe([])
        ->and(app(AccountThrottle::class)->remainingSeconds('acct_burst'))->toBe(0)
        ->and(Cache::lock('fansapi:profile-run:'.$id, 1)->get())->toBeTrue()
        ->and(Cache::lock(UniqueLock::getKey(new RefreshProfileJob($id)), 1)->get())->toBeTrue()
        ->and(Redis::get('fansapi:account-slot:acct_burst1'))->toBeNull();
});

it('refuses to start while the queue holds any job, and names the command that empties it', function () {
    Queue::fake();
    Queue::push(new RefreshProfileJob(1), '', 'default');

    $this->artisan('workload:run')
        ->expectsOutputToContain('php artisan queue:clear redis --queue=default')
        ->assertFailed();

    expect(Profile::where('username', 'like', 'workload_%')->count())->toBe(0);
});
