<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Refresh\RefreshAttemptFailed;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => 'safe']);
    app(ScenarioStore::class)->reset();
    $this->logs = captureLogs();
    $this->lastSuccess = now()->subHour()->startOfSecond();
    $this->profile = Profile::factory()->create([
        'account' => 'acct_demo', 'username' => 'madison420ivy',
        'likes' => 120000, 'revision' => 10, 'last_success_at' => $this->lastSuccess,
    ]);
});

it('ends the job as failed with the reason code when the upstream answers 429', function () {
    fakeUpstreamTransport();
    app(ScenarioStore::class)->set('acct_demo', Scenario::RateLimited);

    $run = fn () => RefreshProfileJob::dispatchSync($this->profile->id);

    expect($run)->toThrow(RefreshAttemptFailed::class, 'http_429');
    $fresh = $this->profile->fresh();
    expect($fresh->likes)->toBe(120000)->and($fresh->last_failure_reason)->toBe('http_429');
});

it('completes the job without touching success or failure fields when an older revision is discarded', function () {
    Http::fake(fn () => Http::response('{"likes":100,"revision":9}', 200));

    RefreshProfileJob::dispatchSync($this->profile->id);

    $fresh = $this->profile->fresh();
    $attempt = $fresh->attempts()->sole();
    $line = collect($this->logs->getRecords())->first(fn ($r) => ($r->context['outcome'] ?? null) === 'discarded_older');

    expect($fresh->likes)->toBe(120000)->and($fresh->revision)->toBe(10)
        ->and($fresh->last_success_at->equalTo($this->lastSuccess))->toBeTrue()
        ->and($fresh->last_failure_at)->toBeNull()->and($fresh->last_failure_reason)->toBeNull()
        ->and($attempt->outcome)->toBe('discarded_older')
        ->and($attempt->incoming_revision)->toBe(9)->and($attempt->stored_revision)->toBe(10)
        ->and($line->context['incoming_revision'])->toBe(9)->and($line->context['stored_revision'])->toBe(10);
});

it('moves last success on a confirmation and leaves an earlier failure record in place', function () {
    $this->profile->update(['last_failure_at' => now()->subMinutes(5), 'last_failure_reason' => 'http_500']);
    Http::fake(fn () => Http::response('{"likes":120000,"revision":10}', 200));

    RefreshProfileJob::dispatchSync($this->profile->id);

    $fresh = $this->profile->fresh();
    expect($fresh->attempts()->sole()->outcome)->toBe('confirmed')
        ->and($fresh->last_success_at->greaterThan($this->lastSuccess))->toBeTrue()
        ->and($fresh->last_failure_reason)->toBe('http_500');
});

it('never writes response body content to the logs', function (string $body, int $status) {
    Http::fake(fn () => Http::response($body, $status));

    try {
        RefreshProfileJob::dispatchSync($this->profile->id);
    } catch (RefreshAttemptFailed) {
    }

    $everything = json_encode(array_map(fn ($r) => [$r->message, $r->context], $this->logs->getRecords()));
    expect($everything)->not->toContain('SECRET-BODY-MARKER');
})->with([
    'valid body' => ['{"likes":121000,"revision":11,"name":"SECRET-BODY-MARKER"}', 200],
    'invalid body' => ['{"likes":-1,"revision":11,"name":"SECRET-BODY-MARKER"}', 200],
    'error body' => ['{"error":"SECRET-BODY-MARKER"}', 500],
]);

it('queues one job per profile however many times it is dispatched', function () {
    Queue::fake();

    RefreshProfileJob::dispatch($this->profile->id);
    RefreshProfileJob::dispatch($this->profile->id);
    RefreshProfileJob::dispatch(Profile::factory()->create()->id);

    Queue::assertPushed(RefreshProfileJob::class, 2);
});

it('keeps the unique lock longer than the job timeout so a dead worker cannot block a profile for ever', function () {
    $job = new RefreshProfileJob($this->profile->id);

    expect($job->uniqueFor())->toBeGreaterThan($job->timeout)->and($job->uniqueFor())->toBeLessThan(86400);
});

it('queues one job per profile on a real Redis lock', function () {
    config(['cache.default' => 'redis']);
    Cache::store('redis')->lock(UniqueLock::getKey(new RefreshProfileJob($this->profile->id)))->forceRelease();
    Queue::fake();

    RefreshProfileJob::dispatch($this->profile->id);
    RefreshProfileJob::dispatch($this->profile->id);

    Queue::assertPushed(RefreshProfileJob::class, 1);
    Cache::store('redis')->lock(UniqueLock::getKey(new RefreshProfileJob($this->profile->id)))->forceRelease();
});

it('records a replay of a job whose write was already committed as a confirmation and keeps the data', function () {
    Http::fake(fn () => Http::response('{"likes":121000,"revision":11,"name":"Same"}', 200));
    $job = new RefreshProfileJob($this->profile->id);

    app()->call([$job, 'handle']);
    $afterFirst = $this->profile->fresh();
    app()->call([$job, 'handle']);
    $afterReplay = $this->profile->fresh();

    expect($afterReplay->likes)->toBe($afterFirst->likes)->and($afterReplay->revision)->toBe($afterFirst->revision)
        ->and($afterReplay->details)->toBe($afterFirst->details)
        ->and($afterReplay->attempts()->orderBy('id')->get()->pluck('outcome')->all())->toBe(['applied', 'confirmed'])
        ->and(Profile::count())->toBe(1);
});
