<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Refresh\RefreshAttemptFailed;
use App\Refresh\RefreshResult;
use App\Refresh\ResponseHandler;
use App\Upstream\UpstreamResponse;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\Support\FakeDelivery;

/*
 | An error the job did not plan for (a bug, a database that is down, a deleted profile) is not a failure the
 | retry policy knows. It must not be retried in a tight loop, must not leave a "running" attempt behind, and
 | must end after a few exceptions with a reason that says what it was.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fansapi.handler' => 'safe', 'fansapi.queue.protection' => 'on']);
    Redis::flushdb();
    Cache::flush();
    $this->logs = captureLogs();
    fixRandomness(0.0);
    fakeUpstreamTransport();
    $this->profile = Profile::factory()->create(['account' => 'acct_demo', 'username' => 'madison420ivy']);
});

function handlerThatThrows(): void
{
    app()->bind(ResponseHandler::class, fn () => new class implements ResponseHandler
    {
        public function handle(Profile $profile, UpstreamResponse $response): RefreshResult
        {
            throw new RuntimeException('database exploded');
        }
    });
}

it('drops the job quietly when its profile no longer exists', function () {
    $job = new RefreshProfileJob($this->profile->id);
    $this->profile->delete();

    $delivery = deliver($job);

    expect($delivery->thrown)->toBeNull()
        ->and($delivery->isDeleted())->toBeTrue()
        ->and($delivery->isReleased())->toBeFalse();
    expect(collect($this->logs->getRecords())->contains(fn ($r) => str_contains($r->message, 'no longer exists')))->toBeTrue();
});

it('closes the running attempt as unexpected_error and lets the exception through', function () {
    handlerThatThrows();

    $delivery = deliver(new RefreshProfileJob($this->profile->id));

    $row = $this->profile->attempts()->sole();
    expect($delivery->thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($row->outcome)->toBe('failed')
        ->and($row->failure_reason)->toBe('unexpected_error')
        ->and($row->decision)->toBe('retry')
        ->and($row->finished_at)->not->toBeNull()
        ->and($this->profile->attempts()->where('outcome', 'running')->count())->toBe(0)
        ->and($this->profile->fresh()->likes)->toBe(120000);
});

it('does not log the exception message of an unexpected error', function () {
    handlerThatThrows();

    deliver(new RefreshProfileJob($this->profile->id));

    $line = collect($this->logs->getRecords())->first(fn ($r) => str_contains($r->message, 'unexpected error'));
    expect($line)->not->toBeNull()
        ->and($line->context['exception'])->toBe(RuntimeException::class)
        ->and(json_encode($line->context))->not->toContain('database exploded');
});

it('gives up after three unexpected exceptions, not after the pending time', function () {
    expect((new RefreshProfileJob($this->profile->id))->maxExceptions)->toBe(3);
});

it('waits between the tries of an unexpected error, with a spread', function () {
    $job = new RefreshProfileJob($this->profile->id);

    expect($job->backoff())->toBe([5, 15, 30]);

    fixRandomness(1.0);

    expect($job->backoff())->toBe([6, 18, 36]);
});

it('ends a job that failed on an unexpected error with that reason, once', function () {
    handlerThatThrows();
    $job = new RefreshProfileJob($this->profile->id);
    deliver($job);

    $job->failed(new RuntimeException('database exploded'));

    $row = $this->profile->attempts()->sole();
    expect($row->failure_reason)->toBe('unexpected_error')
        ->and($row->decision)->toBe('give_up')
        ->and($this->profile->fresh()->last_failure_reason)->toBe('unexpected_error')
        ->and($this->profile->fresh()->likes)->toBe(120000);
});

it('records unexpected_error even when no attempt row exists yet', function () {
    $job = new RefreshProfileJob($this->profile->id);

    $job->failed(new RuntimeException('could not resolve the handler'));

    expect($this->profile->attempts()->sole()->failure_reason)->toBe('unexpected_error')
        ->and($this->profile->fresh()->last_failure_reason)->toBe('unexpected_error');
});

it('leaves the sync-driver failure of an already recorded attempt alone', function () {
    $job = new RefreshProfileJob($this->profile->id);
    $this->profile->attempts()->create([
        'job_uuid' => 'job-1', 'attempt' => 1, 'handler' => 'x', 'outcome' => 'failed',
        'failure_reason' => 'http_500', 'failure_class' => 'temporary', 'decision' => 'retry',
    ]);

    $job->failed(new RefreshAttemptFailed('http_500'));

    expect($this->profile->attempts()->count())->toBe(1)
        ->and($this->profile->fresh()->last_failure_reason)->toBeNull();
});

it('does not report a deliberate give-up as an application exception', function () {
    expect(app(ExceptionHandler::class)->shouldReport(new RefreshAttemptFailed('http_500')))->toBeFalse()
        ->and(app(ExceptionHandler::class)->shouldReport(new RuntimeException('bug')))->toBeTrue();
});

it('closes only the attempts of the job that failed, not those of another job of the same profile', function () {
    // job-1 ran and was put back; later a second job of the same profile (the lock had expired) started an attempt.
    $this->profile->attempts()->create([
        'job_uuid' => 'job-1', 'attempt' => 1, 'handler' => 'x', 'outcome' => 'failed',
        'failure_reason' => 'http_500', 'failure_class' => 'temporary', 'decision' => 'retry',
    ]);
    $other = $this->profile->attempts()->create([
        'job_uuid' => 'job-2', 'attempt' => 1, 'handler' => 'x', 'outcome' => 'running', 'started_at' => now(),
    ]);

    $job = new RefreshProfileJob($this->profile->id);
    $job->setJob(new FakeDelivery('job-1', 3));
    $job->failed(new MaxAttemptsExceededException('too long'));

    expect($other->fresh()->outcome)->toBe('running')
        ->and($other->fresh()->decision)->toBeNull()
        ->and($this->profile->attempts()->where('job_uuid', 'job-1')->latest('id')->first()->failure_reason)->toBe('pending_time_exceeded');
});
