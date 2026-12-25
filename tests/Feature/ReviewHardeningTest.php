<?php

use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/* Findings of the Laravel best-practices review that are decided by behaviour (spec scaling-and-delivery, review). */

uses(RefreshDatabase::class);

it('refuses to lazy-load a relation outside production', function () {
    // Laravel only guards models loaded together (a loop), which is where an N+1 would happen.
    Profile::factory()->count(2)->create();

    expect(fn () => Profile::query()->get()->first()->attempts)->toThrow(LazyLoadingViolationException::class);
});

it('ignores mass-assigned keys that are not data fields', function () {
    $profile = (new Profile)->fill(['id' => 99, 'username' => 'x', 'account' => 'a', 'remember_token' => 'z']);

    expect($profile->getKey())->toBeNull()
        ->and($profile->username)->toBe('x')
        ->and($profile->getAttributes())->not->toHaveKey('remember_token');
});

it('ignores mass-assigned keys of an attempt that are not its own columns', function () {
    $attempt = (new RefreshAttempt)->fill(['id' => 5, 'job_uuid' => 'j', 'outcome' => 'applied']);

    expect($attempt->getKey())->toBeNull()
        ->and($attempt->job_uuid)->toBe('j');
});

it('indexes the attempts by profile', function () {
    expect(Schema::hasIndex('refresh_attempts', ['profile_id']))->toBeTrue();
});
