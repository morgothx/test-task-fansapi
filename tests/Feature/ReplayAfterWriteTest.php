<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => 'safe', 'fansapi.queue.protection' => 'on']);
    app(ScenarioStore::class)->reset();
    fakeUpstreamTransport();
    Carbon::setTestNow('2026-12-23 10:00:00');
    $this->profile = Profile::factory()->create([
        'account' => 'acct_demo', 'username' => 'madison420ivy', 'likes' => 120000, 'revision' => 10,
    ]);
    app(ScenarioStore::class)->set('acct_demo', Scenario::NewFormat);
});
afterEach(fn () => Carbon::setTestNow());

it('leaves the stored data as it was when the same job runs again after its write', function () {
    $job = new RefreshProfileJob($this->profile->id);
    deliver($job, 1, 'job-replayed');
    $afterWrite = $this->profile->fresh();
    Carbon::setTestNow(now()->addMinute());

    $replay = deliver($job, 2, 'job-replayed'); // same job id: the payload pushed again

    $afterReplay = $this->profile->fresh();
    expect($replay->isReleased())->toBeFalse()->and($replay->hasFailed())->toBeFalse()
        ->and([$afterReplay->likes, $afterReplay->revision])->toBe([$afterWrite->likes, $afterWrite->revision])
        ->and([$afterReplay->likes, $afterReplay->revision])->toBe([121000, 11])
        ->and($afterReplay->details)->toBe($afterWrite->details)
        ->and($afterReplay->last_failure_reason)->toBeNull()
        ->and(Profile::where('username', 'madison420ivy')->count())->toBe(1)
        ->and($this->profile->attempts()->orderBy('id')->pluck('outcome')->all())->toBe(['applied', 'confirmed'])
        ->and($this->profile->attempts()->pluck('job_uuid')->unique()->all())->toBe(['job-replayed']);
});

it('moves only the success time on a replay', function () {
    $job = new RefreshProfileJob($this->profile->id);
    deliver($job, 1, 'job-replayed');
    $firstSuccess = $this->profile->fresh()->last_success_at;
    Carbon::setTestNow(now()->addMinute());

    deliver($job, 2, 'job-replayed');

    expect($this->profile->fresh()->last_success_at->gt($firstSuccess))->toBeTrue();
});

it('refuses to run on the sync driver, which cannot push a payload again', function () {
    config(['queue.default' => 'sync']);

    $this->artisan('incident:replay')
        ->expectsOutputToContain('use a real queue')
        ->assertFailed();

    expect($this->profile->attempts()->count())->toBe(0);
});
