<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Profiles\DueProfiles;
use App\Queue\RetryBudgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
 | "Avoid repeatedly scheduling work that is already pending." A profile the scheduler has queued is marked
 | (refresh_queued_at) and is left out of the next scans for as long as its unique job may legitimately live. A job
 | that was lost does not block the profile for good: the mark expires with the unique-job lock.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    Queue::fake();
});

it('queues a due profile once: the next scan does not see it again', function () {
    Profile::factory()->create(['username' => 'never_attempted', 'likes' => null, 'last_attempt_at' => null, 'revision' => null]);

    $this->artisan('profiles:dispatch-due')->expectsOutputToContain('1 profile due')->assertSuccessful();
    Cache::flush(); // the unique-job lock is not what is being tested
    $this->artisan('profiles:dispatch-due')->expectsOutputToContain('0 profiles due')->assertSuccessful();

    Queue::assertPushed(RefreshProfileJob::class, 1);
});

it('marks the profile with the time it was queued', function () {
    $profile = Profile::factory()->create(['likes' => 50, 'last_attempt_at' => null]);

    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    expect($profile->fresh()->refresh_queued_at->equalTo(now()))->toBeTrue();
});

it('leaves a queued profile out even when it is long overdue', function () {
    Profile::factory()->create(['username' => 'overdue', 'likes' => 500000, 'last_attempt_at' => now()->subDays(5), 'refresh_queued_at' => now()->subSeconds(30)]);

    expect(app(DueProfiles::class)->query()->count())->toBe(0);
});

it('schedules a profile again once the mark is older than the unique-job lock', function () {
    $lock = app(RetryBudgets::class)->uniqueSeconds();
    Profile::factory()->create(['username' => 'lost_job', 'likes' => 500000, 'last_attempt_at' => now()->subDays(5), 'refresh_queued_at' => now()->subSeconds($lock - 1)]);

    expect(app(DueProfiles::class)->query()->count())->toBe(0);

    $this->travel(2)->seconds();

    expect(app(DueProfiles::class)->query()->pluck('username')->all())->toBe(['lost_job']);
});

it('does not mark profiles that are not due', function () {
    $fresh = Profile::factory()->create(['likes' => 500000, 'last_attempt_at' => now()->subHour()]);

    $this->artisan('profiles:dispatch-due')->expectsOutputToContain('0 profiles due')->assertSuccessful();

    expect($fresh->fresh()->refresh_queued_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('a repaired profile is not left out of the next scan by an old mark', function () {
    config(['fansapi.handler' => 'safe']);
    $profile = Profile::factory()->create(['likes' => 0, 'revision' => 11, 'refresh_queued_at' => now()->subSeconds(10)]);
    $profile->attempts()->create(['job_uuid' => 'j', 'attempt' => 1, 'handler' => 'x', 'outcome' => 'marked_success', 'http_status' => 200, 'started_at' => now()]);

    $this->artisan('profiles:repair', ['--since' => now()->subMinute()->toDateTimeString()])->assertSuccessful();

    expect($profile->fresh()->refresh_queued_at)->toBeNull();
});
