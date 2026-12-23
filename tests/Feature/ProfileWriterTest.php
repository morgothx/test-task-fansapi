<?php

use App\Models\Profile;
use App\Refresh\ParsedProfile;
use App\Refresh\ProfileWriter;
use App\Refresh\RefreshOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->lastSuccess = now()->subHour()->startOfSecond();
    $this->profile = Profile::factory()->create(['likes' => 120000, 'revision' => 10, 'last_success_at' => $this->lastSuccess]);
    $this->writer = app(ProfileWriter::class);
});

it('applies likes, revision and fields in one write when the revision is higher', function () {
    $result = $this->writer->applyIfNewer($this->profile, new ParsedProfile(121000, 11, ['name' => 'New', 'posts_count' => 4]));

    $fresh = $this->profile->fresh();
    expect($result->outcome)->toBe(RefreshOutcome::Applied)
        ->and($fresh->likes)->toBe(121000)->and($fresh->revision)->toBe(11)
        ->and($fresh->details)->toBe(['name' => 'New', 'posts_count' => 4])
        ->and($fresh->last_success_at->greaterThan($this->lastSuccess))->toBeTrue();
});

it('accepts the first response of a profile that has no stored revision', function () {
    $profile = Profile::factory()->create(['likes' => null, 'revision' => null, 'last_success_at' => null]);

    $result = $this->writer->applyIfNewer($profile, new ParsedProfile(5, 1));

    expect($result->outcome)->toBe(RefreshOutcome::Applied)
        ->and($profile->fresh()->likes)->toBe(5)->and($profile->fresh()->revision)->toBe(1);
});

it('ends at the highest revision whichever order the responses arrive in', function (array $order) {
    foreach ($order as [$likes, $revision]) {
        $this->writer->applyIfNewer($this->profile, new ParsedProfile($likes, $revision));
    }

    expect($this->profile->fresh()->revision)->toBe(12)->and($this->profile->fresh()->likes)->toBe(122000);
})->with([
    'ascending' => [[[121000, 11], [122000, 12]]],
    'descending' => [[[122000, 12], [121000, 11]]],
    'newest first, then the stored one again' => [[[122000, 12], [120000, 10], [121000, 11]]],
]);

it('discards a lower revision, changes nothing and reports both revisions', function () {
    $result = $this->writer->applyIfNewer($this->profile, new ParsedProfile(100, 9, ['name' => 'Old']));

    $fresh = $this->profile->fresh();
    expect($result->outcome)->toBe(RefreshOutcome::DiscardedOlder)
        ->and($result->incomingRevision)->toBe(9)->and($result->storedRevision)->toBe(10)
        ->and($fresh->likes)->toBe(120000)->and($fresh->revision)->toBe(10)->and($fresh->details)->toBeNull()
        ->and($fresh->last_success_at->equalTo($this->lastSuccess))->toBeTrue();
});

it('confirms an equal revision by moving only the last success time', function () {
    $result = $this->writer->applyIfNewer($this->profile, new ParsedProfile(999, 10, ['name' => 'Same revision']));

    $fresh = $this->profile->fresh();
    expect($result->outcome)->toBe(RefreshOutcome::Confirmed)
        ->and($fresh->likes)->toBe(120000)->and($fresh->revision)->toBe(10)->and($fresh->details)->toBeNull()
        ->and($fresh->last_success_at->greaterThan($this->lastSuccess))->toBeTrue();
});

it('records a failure without touching likes, revision, details or the last success time', function () {
    $this->profile->update(['details' => ['name' => 'Keep']]);

    $this->writer->recordFailure($this->profile, 'http_429');

    $fresh = $this->profile->fresh();
    expect($fresh->last_failure_reason)->toBe('http_429')->and($fresh->last_failure_at)->not->toBeNull()
        ->and($fresh->likes)->toBe(120000)->and($fresh->revision)->toBe(10)->and($fresh->details)->toBe(['name' => 'Keep'])
        ->and($fresh->last_success_at->equalTo($this->lastSuccess))->toBeTrue();
});

it('leaves the failure values alone when a later response is applied', function () {
    $this->writer->recordFailure($this->profile, 'http_500');
    $failedAt = $this->profile->fresh()->last_failure_at;

    $this->writer->applyIfNewer($this->profile, new ParsedProfile(121000, 11));

    $fresh = $this->profile->fresh();
    expect($fresh->last_failure_reason)->toBe('http_500')->and($fresh->last_failure_at->equalTo($failedAt))->toBeTrue();
});
