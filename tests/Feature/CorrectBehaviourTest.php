<?php

/**
 * What a refresh MUST do, driven through the real job, the real handler binding and the real
 * attempt rows. The handler under test comes from TEST_HANDLER (default: the correct one), so the
 * very same file is run against the broken handler to prove each rule fails there first.
 * Every case starts from the last valid data: 120,000 likes, revision 10.
 */

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => env('TEST_HANDLER', 'safe')]);
    app(ScenarioStore::class)->reset();
    $this->lastSuccess = now()->subHour()->startOfSecond();
    $this->profile = Profile::factory()->create([
        'account' => 'acct_demo', 'username' => 'madison420ivy',
        'likes' => 120000, 'revision' => 10, 'last_success_at' => $this->lastSuccess,
    ]);
});

/** Run one refresh; a job that ends failed is part of the contract, so the exception is not the assertion. */
function refreshOnce(Profile $profile): Profile
{
    try {
        RefreshProfileJob::dispatchSync($profile->id);
    } catch (Throwable) {
        // the stored data and the attempt row are what is asserted, never the job status
    }

    return $profile->fresh();
}

function refreshFromScenario(Scenario $scenario, Profile $profile): Profile
{
    fakeUpstreamTransport();
    app(ScenarioStore::class)->set($profile->account, $scenario);

    return refreshOnce($profile);
}

function refreshWithBody(string $body, Profile $profile, int $status = 200): Profile
{
    Http::fake(fn () => Http::response($body, $status));

    return refreshOnce($profile);
}

it('keeps the new format likes and revision instead of zeroing them', function () {
    $p = refreshFromScenario(Scenario::NewFormat, $this->profile);

    expect($p->likes)->toBe(121000)->and($p->revision)->toBe(11)
        ->and($p->attempts()->sole()->outcome)->toBe('applied');
});

it('treats a missing likes field as invalid and keeps the last valid data', function () {
    $p = refreshWithBody('{"revision":11}', $this->profile);

    expect($p->likes)->toBe(120000)->and($p->revision)->toBe(10)
        ->and($p->last_success_at->equalTo($this->lastSuccess))->toBeTrue()
        ->and($p->attempts()->sole()->outcome)->toBe('failed');
});

it('stores an explicit zero as a real value', function () {
    $p = refreshWithBody('{"likes":0,"revision":11}', $this->profile);

    expect($p->likes)->toBe(0)->and($p->revision)->toBe(11)
        ->and($p->attempts()->sole()->outcome)->toBe('applied');
});

it('does not count a failed response as a success and records the failure separately', function (Scenario $scenario, string $reason) {
    $p = refreshFromScenario($scenario, $this->profile);
    $attempt = $p->attempts()->sole();

    expect($p->likes)->toBe(120000)->and($p->revision)->toBe(10)
        ->and($p->last_success_at->equalTo($this->lastSuccess))->toBeTrue()
        ->and($p->last_attempt_at)->not->toBeNull()
        ->and($p->last_failure_at)->not->toBeNull()
        ->and($p->last_failure_reason)->toBe($reason)
        ->and($attempt->outcome)->toBe('failed')->and($attempt->failure_reason)->toBe($reason);
})->with([
    '429 rate limited' => [Scenario::RateLimited, 'http_429'],
    '500 empty body' => [Scenario::ServerError, 'http_500'],
    '404 account not found' => [Scenario::AccountNotFound, 'account_not_found'],
]);

it('treats a timeout as a failure with unknown outcome and keeps the data', function () {
    fakeUpstreamTransport(timeout: true);

    $p = refreshOnce($this->profile);

    expect($p->likes)->toBe(120000)->and($p->revision)->toBe(10)
        ->and($p->last_success_at->equalTo($this->lastSuccess))->toBeTrue()
        ->and($p->last_failure_reason)->toBe('no_response')
        ->and($p->attempts()->sole()->outcome)->toBe('failed');
});

it('discards an older revision that arrives after a newer one', function () {
    fakeUpstreamTransport();
    app(ScenarioStore::class)->set('acct_demo', Scenario::OlderRevision);

    $afterNewer = refreshOnce($this->profile);
    $afterOlder = refreshOnce($this->profile);

    expect($afterNewer->likes)->toBe(121000)->and($afterNewer->revision)->toBe(11)
        ->and($afterOlder->likes)->toBe(121000)->and($afterOlder->revision)->toBe(11)
        ->and($afterOlder->attempts()->orderBy('id')->get()->last()->outcome)->toBe('discarded_older');
});

it('leaves the same data when the same refresh runs twice and records the second as a confirmation', function () {
    $body = '{"likes":121000,"revision":11}';

    $first = refreshWithBody($body, $this->profile);
    $second = refreshWithBody($body, $this->profile);

    expect($second->likes)->toBe($first->likes)->and($second->revision)->toBe($first->revision)
        ->and($second->attempts()->orderBy('id')->get()->last()->outcome)->toBe('confirmed')
        ->and(Profile::where('username', 'madison420ivy')->count())->toBe(1);
});
