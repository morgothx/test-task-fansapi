<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Refresh\BrokenResponseHandler;
use App\Refresh\RefreshAttemptFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => 'broken']); // these tests record the broken handler's attempt rows
    app(ScenarioStore::class)->reset();
    $this->logs = captureLogs();
    $this->profile = Profile::factory()->create(['account' => 'acct_demo', 'username' => 'madison420ivy', 'likes' => 120000, 'revision' => 10]);
});

it('writes every job log line with account, profile, job id and attempt', function () {
    fakeUpstreamTransport();

    RefreshProfileJob::dispatchSync($this->profile->id);

    expect($this->logs->getRecords())->not->toBeEmpty();
    foreach ($this->logs->getRecords() as $record) {
        expect($record->context)->toHaveKeys(['account', 'profile', 'job_id', 'attempt'])
            ->and($record->context['account'])->toBe('acct_demo')
            ->and($record->context['profile'])->toBe('madison420ivy');
    }
});

it('logs the http status and both rate-limit values of the attempt', function () {
    app(ScenarioStore::class)->set('acct_demo', Scenario::OldFormat);
    fakeUpstreamTransport();

    RefreshProfileJob::dispatchSync($this->profile->id);

    $line = collect($this->logs->getRecords())->first(fn ($r) => isset($r->context['http_status']));
    expect($line->context['http_status'])->toBe(200)
        ->and($line->context['rate_limit_limit'])->toBe(60)
        ->and($line->context['rate_limit_remaining'])->toBe(59);
});

it('logs an unknown outcome, fails the job and leaves stored data untouched when nothing arrives', function () {
    fakeUpstreamTransport(timeout: true);

    expect(fn () => RefreshProfileJob::dispatchSync($this->profile->id))->toThrow(RefreshAttemptFailed::class);

    $line = collect($this->logs->getRecords())->first(fn ($r) => ($r->context['outcome'] ?? null) === 'unknown');
    $fresh = $this->profile->fresh();
    $attempt = $fresh->attempts()->sole();

    expect($line)->not->toBeNull()
        ->and($fresh->likes)->toBe(120000)->and($fresh->revision)->toBe(10)
        ->and($fresh->last_success_at->equalTo($this->profile->last_success_at))->toBeTrue()
        ->and($fresh->last_attempt_at)->not->toBeNull()
        ->and($attempt->outcome)->toBe('failed')->and($attempt->failure_reason)->toBe('no_response')->and($attempt->http_status)->toBeNull();
});

it('never writes response bodies or other payload content to the logs', function () {
    app(ScenarioStore::class)->set('acct_demo', Scenario::OldFormat);
    fakeUpstreamTransport();

    RefreshProfileJob::dispatchSync($this->profile->id);

    $all = json_encode(array_map(fn ($r) => [$r->message, $r->context], $this->logs->getRecords()));
    expect($all)->not->toContain('Synthetic Creator')->not->toContain('Not real profile data')->not->toContain('posts_count');
    $line = collect($this->logs->getRecords())->first(fn ($r) => isset($r->context['body_bytes']));
    expect($line->context['body_bytes'])->toBeGreaterThan(0);
});

it('clears the log context when the job ends', function () {
    fakeUpstreamTransport();

    RefreshProfileJob::dispatchSync($this->profile->id);
    Log::info('unrelated line');

    $last = collect($this->logs->getRecords())->last();
    expect($last->message)->toBe('unrelated line')->and($last->context)->not->toHaveKey('account');
});

it('records an attempt row with the handler class and the http status', function () {
    fakeUpstreamTransport();

    RefreshProfileJob::dispatchSync($this->profile->id);

    $attempt = $this->profile->attempts()->sole();
    expect($attempt->handler)->toBe(BrokenResponseHandler::class)
        ->and($attempt->outcome)->toBe('marked_success')
        ->and($attempt->http_status)->toBe(200)
        ->and($attempt->rate_limit_limit)->toBe(60)
        ->and($attempt->attempt)->toBe(1)
        ->and($attempt->job_uuid)->not->toBeEmpty();
});
