<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Refresh\RefreshAttemptFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/*
 | How the refresh job behaves under queue protection. Names pinned here, used by the implementation:
 |   failure classes  rate_limited | temporary | permanent
 |   decisions        complete | retry | release | give_up | hold
 |   held reasons     account_cooling | account_limit | profile_busy
 |   profile run lock Cache lock `fansapi:profile-run:{profile id}`
 |   account slots    Redis funnel `fansapi:account-slot:{account}`
 | Time is frozen and moved by hand; the random source is replaced by a fixed fraction of each range.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => 'safe', 'fansapi.queue.protection' => 'on']);
    Redis::flushdb();
    Cache::flush();
    $this->upstream = app(ScenarioStore::class);
    $this->upstream->reset();
    $this->logs = captureLogs();
    Carbon::setTestNow('2026-12-23 10:00:00');
    fixRandomness(0.0);
    fakeUpstreamTransport();

    $make = fn (string $account, string $username) => Profile::factory()->create([
        'account' => $account, 'username' => $username, 'likes' => 120000, 'revision' => 10,
    ]);
    $this->burst = $make('acct_burst', 'workload_burst_01');
    $this->burstTwo = $make('acct_burst', 'workload_burst_02');
    $this->healthy = $make('acct_ok', 'workload_ok_01');
});

afterEach(fn () => Carbon::setTestNow());

function later(int $seconds): void
{
    Carbon::setTestNow(now()->addSeconds($seconds));
}

function rows(Profile $profile)
{
    return $profile->attempts()->orderBy('id')->get();
}

/** Answer every request with this response (first drops the scenario transport that beforeEach installed). */
function respondWith(int $status, array $headers = [], string $body = '{"error":"Too Many Requests"}'): void
{
    Http::swap(new Factory);
    Http::fake(fn () => Http::response($body, $status, $headers));
}

/* ---------- rate limits ---------- */

it('releases a 429 that announces Retry-After for at least that long, plus a spread', function (float $fraction, int $expected) {
    fixRandomness($fraction);
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter); // announces 4 s

    $delivery = deliver(new RefreshProfileJob($this->burst->id));

    $row = rows($this->burst)->sole();
    expect($delivery->isReleased())->toBeTrue()
        ->and($delivery->releaseDelay)->toBe($expected)
        ->and($delivery->hasFailed())->toBeFalse()
        ->and($row->failure_class)->toBe('rate_limited')
        ->and($row->decision)->toBe('release')
        ->and($row->delay_ms)->toBe($expected * 1000)
        ->and($this->burst->fresh()->likes)->toBe(120000)
        ->and($this->burst->fresh()->last_failure_reason)->toBe('http_429');
})->with([
    'no spread' => [0.0, 4],
    'full spread (5 s)' => [1.0, 9],
]);

it('bounds a huge Retry-After by the configured maximum', function () {
    respondWith(429, ['Retry-After' => '3600']);

    $delivery = deliver(new RefreshProfileJob($this->burst->id));

    expect($delivery->releaseDelay)->toBe(20);
});

it('understands Retry-After given as an HTTP date', function () {
    respondWith(429, ['Retry-After' => 'Wed, 23 Dec 2026 10:00:10 GMT']);

    $delivery = deliver(new RefreshProfileJob($this->burst->id));

    expect($delivery->releaseDelay)->toBe(10);
});

it('ignores an unusable Retry-After and releases within the random range', function (string $header, float $fraction, int $expected) {
    fixRandomness($fraction);
    respondWith(429, ['Retry-After' => $header]);

    $delivery = deliver(new RefreshProfileJob($this->burst->id));

    expect($delivery->releaseDelay)->toBe($expected);
})->with([
    'empty, lowest' => ['', 0.0, 3],
    'negative, highest' => ['-5', 1.0, 8],
    'garbage, lowest' => ['soon', 0.0, 3],
]);

it('releases a 429 without Retry-After within the configured range', function (float $fraction, int $expected) {
    fixRandomness($fraction);
    $this->upstream->set('acct_burst', Scenario::RateLimited);

    $delivery = deliver(new RefreshProfileJob($this->burst->id));

    expect($delivery->releaseDelay)->toBe($expected);
})->with([[0.0, 3], [1.0, 8]]);

it('ends the job with its own reason when the rate-limit releases are spent', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimited);
    $job = new RefreshProfileJob($this->burst->id);

    foreach (range(1, 6) as $delivery) {
        expect(deliver($job, $delivery)->isReleased())->toBeTrue();
        later(60);
    }
    $last = deliver($job, 7);

    expect($last->hasFailed())->toBeTrue()
        ->and($last->isReleased())->toBeFalse()
        ->and($last->thrown)->not->toBeNull()
        ->and($this->burst->fresh()->last_failure_reason)->toBe('rate_limit_exhausted')
        ->and(rows($this->burst)->last()->decision)->toBe('give_up');
});

it('does not spend the temporary budget on rate limits', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimited);
    $job = new RefreshProfileJob($this->burst->id);
    foreach (range(1, 6) as $delivery) {
        deliver($job, $delivery);
        later(60);
    }

    $this->upstream->set('acct_burst', Scenario::ServerError);
    $afterwards = deliver($job, 7);

    expect($afterwards->isReleased())->toBeTrue()->and($afterwards->hasFailed())->toBeFalse();
});

/* ---------- temporary failures ---------- */

it('retries a temporary failure after a jittered, doubling, bounded delay', function (float $fraction, array $expected) {
    fixRandomness($fraction);
    $this->upstream->set('acct_burst', Scenario::ServerError);
    $job = new RefreshProfileJob($this->burst->id);

    $delays = [];
    foreach ([1, 2, 3] as $delivery) {
        $result = deliver($job, $delivery);
        $delays[] = $result->releaseDelay;
        expect($result->isReleased())->toBeTrue();
    }

    expect($delays)->toBe($expected)
        ->and(rows($this->burst)->pluck('failure_class')->unique()->all())->toBe(['temporary'])
        ->and(rows($this->burst)->pluck('decision')->unique()->all())->toBe(['retry']);
})->with([
    'lowest jitter (half)' => [0.0, [1, 2, 4]],
    'highest jitter (full)' => [1.0, [2, 4, 8]],
]);

it('ends the job as failed on the fourth temporary failure, keeping the last reason', function () {
    $this->upstream->set('acct_burst', Scenario::ServerError);
    $job = new RefreshProfileJob($this->burst->id);
    foreach ([1, 2, 3] as $delivery) {
        deliver($job, $delivery);
    }

    $fourth = deliver($job, 4);

    expect($fourth->hasFailed())->toBeTrue()
        ->and($fourth->isReleased())->toBeFalse()
        ->and($this->burst->fresh()->last_failure_reason)->toBe('http_500')
        ->and(rows($this->burst))->toHaveCount(4)
        ->and(rows($this->burst)->last()->decision)->toBe('give_up');
});

it('treats a missing response (timeout) as a temporary failure', function () {
    fakeUpstreamTransport(timeout: true);

    $delivery = deliver(new RefreshProfileJob($this->burst->id));

    expect($delivery->isReleased())->toBeTrue()
        ->and(rows($this->burst)->sole()->failure_class)->toBe('temporary')
        ->and($this->burst->fresh()->last_failure_reason)->toBe('no_response')
        ->and($this->burst->fresh()->likes)->toBe(120000);
});

it('records the success of a retry after an earlier failure and keeps the history', function () {
    $this->upstream->set('acct_burst', Scenario::ServerError);
    $job = new RefreshProfileJob($this->burst->id);
    deliver($job, 1);

    $this->upstream->set('acct_burst', Scenario::NewFormat);
    later(10);
    $second = deliver($job, 2);

    expect($second->isReleased())->toBeFalse()->and($second->hasFailed())->toBeFalse()
        ->and($this->burst->fresh()->likes)->toBe(121000)
        ->and(rows($this->burst)->pluck('outcome')->all())->toBe(['failed', 'applied']);
})->group('guard');

it('lets an older answer that arrives through a retry change nothing', function () {
    $this->burst->update(['likes' => 121000, 'revision' => 11]);
    $this->upstream->set('acct_burst', Scenario::ServerError);
    $job = new RefreshProfileJob($this->burst->id);
    deliver($job, 1);

    $this->upstream->set('acct_burst', Scenario::OldFormat); // revision 10 answers after revision 11 is stored
    later(10);
    deliver($job, 2);

    expect($this->burst->fresh()->likes)->toBe(121000)
        ->and($this->burst->fresh()->revision)->toBe(11)
        ->and(rows($this->burst)->last()->outcome)->toBe('discarded_older');
})->group('guard');

/* ---------- permanent failures ---------- */

it('never retries a permanent failure', function (Closure $arrange, string $reason) {
    $arrange($this);

    $delivery = deliver(new RefreshProfileJob($this->burst->id));

    expect($delivery->hasFailed())->toBeTrue()
        ->and($delivery->isReleased())->toBeFalse()
        ->and(rows($this->burst)->sole()->failure_class)->toBe('permanent')
        ->and(rows($this->burst)->sole()->decision)->toBe('give_up')
        ->and($this->burst->fresh()->last_failure_reason)->toBe($reason)
        ->and($this->burst->fresh()->likes)->toBe(120000);
})->with([
    'account not found' => [fn ($t) => $t->upstream->set('acct_burst', Scenario::AccountNotFound), 'account_not_found'],
    'malformed body' => [fn () => respondWith(200, [], '{"hello":"world"}'), 'invalid:missing_likes'],
    'forbidden' => [fn () => respondWith(403, [], '{"error":"Forbidden"}'), 'http_403'],
]);

/* ---------- account isolation ---------- */

it('sends no request for an account that is cooling and puts its jobs back', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);
    deliver(new RefreshProfileJob($this->burst->id));
    $before = $this->upstream->responseCounts('acct_burst');

    $other = deliver(new RefreshProfileJob($this->burstTwo->id), 1, 'job-2');

    expect($this->upstream->responseCounts('acct_burst'))->toBe($before)
        ->and($other->isReleased())->toBeTrue()
        ->and($other->hasFailed())->toBeFalse()
        ->and(rows($this->burstTwo)->sole()->outcome)->toBe('held')
        ->and(rows($this->burstTwo)->sole()->held_reason)->toBe('account_cooling')
        ->and(rows($this->burstTwo)->sole()->decision)->toBe('hold');
});

it('keeps refreshing a healthy account while another account cools', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);
    $this->upstream->set('acct_ok', Scenario::NewFormat);
    deliver(new RefreshProfileJob($this->burst->id));

    $healthy = deliver(new RefreshProfileJob($this->healthy->id), 1, 'job-ok');

    expect($healthy->isReleased())->toBeFalse()->and($healthy->hasFailed())->toBeFalse()
        ->and($this->healthy->fresh()->likes)->toBe(121000)
        ->and($this->upstream->responseCounts('acct_ok'))->toBe([200 => 1]);
})->group('guard');

it('resumes an account on its own once the cooling is over, spreading the return of held jobs', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);
    deliver(new RefreshProfileJob($this->burst->id));
    $this->upstream->set('acct_burst', Scenario::NewFormat);

    $held = deliver(new RefreshProfileJob($this->burstTwo->id), 1, 'job-2');
    later(30);
    $resumed = deliver(new RefreshProfileJob($this->burstTwo->id), 2, 'job-2');

    expect($held->isReleased())->toBeTrue()
        ->and($resumed->isReleased())->toBeFalse()
        ->and($this->burstTwo->fresh()->likes)->toBe(121000);
});

it('holds a job when its account is at its concurrency limit and sends no request', function () {
    config(['fansapi.queue.account_limit' => 2]);
    $slots = fn () => Redis::funnel('fansapi:account-slot:acct_burst')->limit(2)->releaseAfter(60)->block(0);
    $this->upstream->set('acct_burst', Scenario::NewFormat);

    $delivery = null;
    $slots()->then(function () use (&$delivery, $slots) {
        $slots()->then(function () use (&$delivery) {
            $delivery = deliver(new RefreshProfileJob($this->burst->id));
        });
    });

    expect($delivery->isReleased())->toBeTrue()
        ->and($delivery->thrown)->toBeNull()
        ->and($this->upstream->responseCounts('acct_burst'))->toBe([])
        ->and(rows($this->burst)->sole()->held_reason)->toBe('account_limit');
});

it('keeps the per-account limit below the number of worker processes of every environment', function () {
    $processes = collect(config('horizon.environments'))->map(fn (array $environment) => $environment['supervisor-1']['maxProcesses']);

    expect($processes->min())->toBeGreaterThan(config('fansapi.queue.account_limit'));
})->group('guard');

it('does not run a second attempt of a profile while one is running, and spends no budget on it', function () {
    $this->upstream->set('acct_burst', Scenario::NewFormat);
    $lock = Cache::lock('fansapi:profile-run:'.$this->burst->id, 60);
    expect($lock->get())->toBeTrue();
    $job = new RefreshProfileJob($this->burst->id);

    foreach (range(1, 12) as $delivery) {
        $held = deliver($job, $delivery);
        expect($held->isReleased())->toBeTrue()->and($held->hasFailed())->toBeFalse();
    }
    $lock->release();
    $free = deliver($job, 13);

    expect($this->upstream->responseCounts('acct_burst'))->toBe([200 => 1])
        ->and(rows($this->burst)->where('held_reason', 'profile_busy'))->toHaveCount(12)
        ->and($free->isReleased())->toBeFalse()
        ->and($this->burst->fresh()->likes)->toBe(121000);
});

/* ---------- lost attempts, timing, numbering ---------- */

it('counts an attempt left running by a dead worker as a lost temporary failure', function () {
    $this->upstream->set('acct_burst', Scenario::NewFormat);
    $this->burst->attempts()->create([
        'job_uuid' => 'job-lost', 'attempt' => 1, 'handler' => 'x', 'outcome' => 'running',
        'started_at' => now()->subMinute(),
    ]);

    $delivery = deliver(new RefreshProfileJob($this->burst->id), 2, 'job-lost');

    $lost = rows($this->burst)->first();
    expect($lost->outcome)->toBe('failed')
        ->and($lost->failure_reason)->toBe('attempt_lost')
        ->and($lost->failure_class)->toBe('temporary')
        ->and($delivery->isReleased())->toBeFalse()
        ->and($this->burst->fresh()->likes)->toBe(121000);
});

it('ends the job without a request when a lost attempt spends the last temporary attempt', function () {
    foreach ([1, 2, 3] as $n) {
        $this->burst->attempts()->create([
            'job_uuid' => 'job-lost', 'attempt' => $n, 'handler' => 'x', 'outcome' => 'failed',
            'failure_reason' => 'http_500', 'failure_class' => 'temporary', 'decision' => 'retry',
        ]);
    }
    $this->burst->attempts()->create(['job_uuid' => 'job-lost', 'attempt' => 4, 'handler' => 'x', 'outcome' => 'running']);

    $delivery = deliver(new RefreshProfileJob($this->burst->id), 5, 'job-lost');

    expect($delivery->hasFailed())->toBeTrue()
        ->and($this->upstream->responseCounts('acct_burst'))->toBe([])
        ->and($this->burst->fresh()->last_failure_reason)->toBe('attempt_lost');
});

it('writes a running row before the request and closes it afterwards', function () {
    $seen = null;
    Http::swap(new Factory);
    Http::fake(function () use (&$seen) {
        $seen = $this->burst->attempts()->where('outcome', 'running')->count();

        return Http::response('{"likes":121000,"revision":11}', 200);
    });

    deliver(new RefreshProfileJob($this->burst->id));

    expect($seen)->toBe(1)
        ->and(rows($this->burst)->sole()->outcome)->toBe('applied')
        ->and(rows($this->burst)->sole()->finished_at)->not->toBeNull();
});

it('stores when the job was ready and when it started, so waiting time can be measured', function () {
    $this->upstream->set('acct_burst', Scenario::ServerError);
    $job = new RefreshProfileJob($this->burst->id);
    later(7); // the job waited 7 s in the queue

    deliver($job, 1);
    later(30);
    deliver($job, 2);

    [$first, $second] = rows($this->burst)->all();
    expect($first->ready_at?->toDateTimeString())->toBe('2026-12-23 10:00:00')
        ->and($first->started_at?->toDateTimeString())->toBe('2026-12-23 10:00:07')
        ->and($second->ready_at?->equalTo($first->next_ready_at))->toBeTrue()
        ->and($second->started_at?->toDateTimeString())->toBe('2026-12-23 10:00:37');
});

it('stores the queue delivery number and the real request number apart', function () {
    $this->upstream->set('acct_burst', Scenario::NewFormat);
    $lock = Cache::lock('fansapi:profile-run:'.$this->burst->id, 60);
    $lock->get();
    $job = new RefreshProfileJob($this->burst->id);
    deliver($job, 1);
    deliver($job, 2);
    $lock->release();
    deliver($job, 3);

    expect(rows($this->burst)->pluck('attempt')->all())->toBe([1, 2, 3])
        ->and(rows($this->burst)->pluck('upstream_attempt')->all())->toBe([null, null, 1]);
});

/* ---------- pending time and the failed hook ---------- */

it('gives every job a maximum pending time counted from its dispatch', function () {
    $job = new RefreshProfileJob($this->burst->id);
    later(100);

    expect(method_exists($job, 'retryUntil'))->toBeTrue()
        ->and($job->retryUntil()->getTimestamp())->toBe(Carbon::parse('2026-12-23 10:00:00')->addSeconds(660)->getTimestamp());
});

it('records pending_time_exceeded when the queue fails the job for waiting too long', function () {
    $this->burst->attempts()->create([
        'job_uuid' => 'job-1', 'attempt' => 1, 'handler' => 'x', 'outcome' => 'failed',
        'failure_reason' => 'http_500', 'failure_class' => 'temporary', 'decision' => 'retry',
    ]);

    $job = new RefreshProfileJob($this->burst->id);
    expect(method_exists($job, 'failed'))->toBeTrue();
    $job->failed(new MaxAttemptsExceededException('too long'));

    expect($this->burst->fresh()->last_failure_reason)->toBe('pending_time_exceeded')
        ->and(rows($this->burst)->last()->failure_reason)->toBe('pending_time_exceeded');
});

it('does not record a second reason when the job already gave up on its own', function () {
    $this->upstream->set('acct_burst', Scenario::AccountNotFound);
    $job = new RefreshProfileJob($this->burst->id);
    deliver($job);
    $rowsBefore = rows($this->burst)->count();

    expect(method_exists($job, 'failed'))->toBeTrue();
    $job->failed(new RuntimeException('worker said failed'));

    expect(rows($this->burst))->toHaveCount($rowsBefore)
        ->and($this->burst->fresh()->last_failure_reason)->toBe('account_not_found');
});

/* ---------- logs ---------- */

it('logs account, profile, job, both attempt numbers, class, decision and delay, and no body', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);

    deliver(new RefreshProfileJob($this->burst->id), 3, 'job-log');

    $line = collect($this->logs->getRecords())->first(fn ($r) => ($r->context['decision'] ?? null) === 'release');
    expect($line)->not->toBeNull()
        ->and($line->context)->toMatchArray([
            'account' => 'acct_burst', 'profile' => 'workload_burst_01', 'job_id' => 'job-log',
            'attempt' => 3, 'upstream_attempt' => 1, 'failure_class' => 'rate_limited',
            'reason' => 'http_429', 'decision' => 'release', 'delay_ms' => 4000,
        ])
        ->and(json_encode($line->context))->not->toContain('Too Many Requests');
});

/* ---------- guards: they protect what already exists and pass from the start ---------- */

it('keeps one attempt and no holds when protection is off, and still protects the data', function () {
    config(['fansapi.queue.protection' => 'off']);
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);
    $job = new RefreshProfileJob($this->burst->id);

    $delivery = deliver($job);

    expect($delivery->isReleased())->toBeFalse()
        ->and($delivery->thrown)->not->toBeNull()
        ->and($this->upstream->responseCounts('acct_burst'))->toBe([429 => 1])
        ->and(rows($this->burst))->toHaveCount(1)
        ->and($this->burst->fresh()->likes)->toBe(120000)
        ->and($this->burst->fresh()->last_failure_reason)->toBe('http_429');
})->group('guard');

/* ---------- the mode belongs to the job ---------- */

it('keeps a job dispatched with protection off behaving as off after the setting turns on', function () {
    config(['fansapi.queue.protection' => 'off']);
    $job = new RefreshProfileJob($this->burst->id);
    config(['fansapi.queue.protection' => 'on']);
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);

    $delivery = deliver($job);

    expect($job->protection)->toBe('off')
        ->and($job->middleware())->toBe([])
        ->and($job->retryUntil())->toBeNull()
        ->and($delivery->isReleased())->toBeFalse()
        ->and($delivery->thrown)->not->toBeNull()
        ->and(rows($this->burst)->sole()->protection)->toBe('off');
});

it('keeps a job dispatched with protection on behaving as on after the setting turns off', function () {
    $job = new RefreshProfileJob($this->burst->id);
    config(['fansapi.queue.protection' => 'off']);
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);

    $delivery = deliver($job);

    expect($job->protection)->toBe('on')
        ->and($job->middleware())->toHaveCount(3)
        ->and($delivery->isReleased())->toBeTrue()
        ->and(rows($this->burst)->sole()->protection)->toBe('on');
});

it('stores the workload run on every row the job writes, held or not', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);
    $first = new RefreshProfileJob($this->burst->id, 'RUN-7');
    $second = new RefreshProfileJob($this->burstTwo->id, 'RUN-7');

    deliver($first, 1, 'job-a');
    deliver($second, 1, 'job-b');

    expect(rows($this->burst)->pluck('run_id')->all())->toBe(['RUN-7'])
        ->and(rows($this->burstTwo)->pluck('run_id')->all())->toBe(['RUN-7'])
        ->and(rows($this->burstTwo)->sole()->outcome)->toBe('held');
});

it('raises the failure when a job that cannot be put back runs without a queue', function () {
    $this->upstream->set('acct_burst', Scenario::RateLimitedRetryAfter);

    expect(fn () => RefreshProfileJob::dispatchSync($this->burst->id))->toThrow(RefreshAttemptFailed::class, 'http_429');
})->group('guard');
