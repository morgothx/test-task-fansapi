<?php

/**
 * RECORD OF THE INCIDENT. These tests PASS because they document what the BROKEN handler does.
 * They are not a statement of correct behaviour: spec 3 adds correct-behaviour tests that fail
 * against this handler. Every case starts from the last valid data: 120,000 likes, revision 10.
 */

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Upstream\NoUpstreamResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => 'broken']);
    app(ScenarioStore::class)->reset();
    $this->lastSuccess = now()->subHour()->startOfSecond();
    $this->profile = Profile::factory()->create([
        'account' => 'acct_demo', 'username' => 'madison420ivy',
        'likes' => 120000, 'revision' => 10, 'last_success_at' => $this->lastSuccess,
    ]);
    fakeUpstreamTransport();
});

function runRefresh(Scenario $scenario, Profile $profile): Profile
{
    app(ScenarioStore::class)->set($profile->account, $scenario);
    RefreshProfileJob::dispatchSync($profile->id);

    return $profile->fresh();
}

it('old format: stays at 120000 / revision 10, success time advances', function () {
    $p = runRefresh(Scenario::OldFormat, $this->profile);

    expect($p->likes)->toBe(120000)->and($p->revision)->toBe(10)
        ->and($p->last_success_at->greaterThan($this->lastSuccess))->toBeTrue();
});

it('new format: likes silently become 0 and revision moves to 11, marked successful', function () {
    $p = runRefresh(Scenario::NewFormat, $this->profile);

    expect($p->likes)->toBe(0)->and($p->revision)->toBe(11)
        ->and($p->last_success_at->greaterThan($this->lastSuccess))->toBeTrue()
        ->and($p->attempts()->sole()->outcome)->toBe('marked_success');
});

it('429, 500 and account_not_found: last valid likes overwritten with 0 and marked successful', function (Scenario $scenario, int $status) {
    $p = runRefresh($scenario, $this->profile);

    expect($p->likes)->toBe(0)->and($p->revision)->toBe(10)
        ->and($p->last_success_at->greaterThan($this->lastSuccess))->toBeTrue()
        ->and($p->attempts()->sole()->http_status)->toBe($status)
        ->and($p->attempts()->sole()->outcome)->toBe('marked_success');
})->with([
    'rate limited' => [Scenario::RateLimited, 429],
    'server error' => [Scenario::ServerError, 500],
    'account not found' => [Scenario::AccountNotFound, 404],
]);

it('older revision: revision 10 is accepted after revision 11 and overwrites newer data', function () {
    $first = runRefresh(Scenario::OlderRevision, $this->profile);
    expect([$first->likes, $first->revision])->toBe([121000, 11]);

    RefreshProfileJob::dispatchSync($this->profile->id);
    $second = $this->profile->fresh();

    expect([$second->likes, $second->revision])->toBe([120000, 10]); // newer data lost
});

it('slow: job fails, nothing is written, no success recorded (a queue problem, spec 4)', function () {
    app(ScenarioStore::class)->set($this->profile->account, Scenario::Slow);
    fakeUpstreamTransport(timeout: true); // the fake throws the timeout; the real 12s sleep is in incident:reproduce

    expect(fn () => RefreshProfileJob::dispatchSync($this->profile->id))->toThrow(NoUpstreamResponse::class);

    $p = $this->profile->fresh();
    expect($p->likes)->toBe(120000)->and($p->revision)->toBe(10)
        ->and($p->last_success_at->equalTo($this->lastSuccess))->toBeTrue()
        ->and($p->attempts()->sole()->outcome)->toBe('no_response');
});
