<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Profiles\DueProfiles;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
});

function profileAttemptedHoursAgo(?int $likes, int|float|null $hours, array $attributes = []): Profile
{
    return Profile::factory()->create($attributes + [
        'likes' => $likes,
        'last_attempt_at' => $hours === null ? null : now()->subHours($hours),
    ]);
}

function dueUsernames(): array
{
    return app(DueProfiles::class)->query()->pluck('username')->all();
}

it('refreshes a profile with more than 100000 likes once its last attempt is over 24 hours old', function (int $likes, float $hoursAgo, bool $due) {
    $profile = profileAttemptedHoursAgo($likes, $hoursAgo);

    expect(in_array($profile->username, dueUsernames(), true))->toBe($due);
})->with([
    'hot, 25h ago' => [100001, 25, true],
    'hot, just under 24h' => [100001, 23.99, false],
    'hot, 71h ago' => [500000, 71, true],
    'exactly 100000 is not hot: 25h ago' => [100000, 25, false],
    'exactly 100000, 71h ago' => [100000, 71, false],
    'exactly 100000, 73h ago' => [100000, 73, true],
    'low likes, 73h ago' => [5, 73, true],
    'zero likes, 71h ago' => [0, 71, false],
]);

it('refreshes a profile without likes on the 72 hour schedule', function (float $hoursAgo, bool $due) {
    $profile = profileAttemptedHoursAgo(null, $hoursAgo);

    expect(in_array($profile->username, dueUsernames(), true))->toBe($due);
})->with([[71, false], [73, true]]);

it('refreshes a profile that was never attempted right away', function () {
    $profile = profileAttemptedHoursAgo(120000, null);

    expect(dueUsernames())->toBe([$profile->username]);
});

it('counts a failed attempt as the last attempt, so a failing profile waits for its next slot', function () {
    $profile = profileAttemptedHoursAgo(120000, 1, ['last_failure_at' => now()->subHour(), 'last_failure_reason' => 'http_500', 'last_success_at' => now()->subDays(5)]);

    expect(dueUsernames())->not->toContain($profile->username);
});

it('queues each due profile once, however many times the command runs', function () {
    Queue::fake();
    $due = profileAttemptedHoursAgo(120000, 30);
    profileAttemptedHoursAgo(120000, 1);

    $this->artisan('profiles:dispatch-due')->expectsOutputToContain('1 profile')->assertSuccessful();
    $this->artisan('profiles:dispatch-due')->assertSuccessful();

    Queue::assertPushed(RefreshProfileJob::class, 1);
    Queue::assertPushed(RefreshProfileJob::class, fn (RefreshProfileJob $job) => $job->profileId === $due->id);
});

it('runs the due check every minute, without overlapping for 5 minutes, on one server', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains($event->command, 'profiles:dispatch-due'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(5)
        ->and($event->onOneServer)->toBeTrue();
});
