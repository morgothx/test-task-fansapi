<?php

use App\Models\Profile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('rejects a second profile with the same username and keeps exactly one', function () {
    Profile::factory()->create(['username' => 'madison420ivy', 'account' => 'acct_a']);

    // Savepoint: Postgres aborts the surrounding test transaction after a violation.
    expect(fn () => DB::transaction(fn () => Profile::factory()->create(['username' => 'madison420ivy', 'account' => 'acct_b'])))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(Profile::where('username', 'madison420ivy')->count())->toBe(1);
});

it('stores last attempt and last success as separate values', function () {
    $profile = Profile::factory()->create(['last_attempt_at' => now(), 'last_success_at' => null]);

    expect($profile->fresh()->last_attempt_at)->not->toBeNull()
        ->and($profile->fresh()->last_success_at)->toBeNull();
});

it('creates the baseline profile repeatably at 120000 likes and revision 10', function () {
    $this->artisan('incident:baseline')->assertSuccessful();
    Profile::where('username', 'madison420ivy')->update(['likes' => 0, 'revision' => 11]);
    $this->artisan('incident:baseline')->assertSuccessful();

    $profile = Profile::where('username', 'madison420ivy')->sole();
    expect(Profile::count())->toBe(1)
        ->and($profile->likes)->toBe(120000)
        ->and($profile->revision)->toBe(10)
        ->and($profile->last_success_at)->not->toBeNull();
});

it('clears failure bookkeeping and stored details when the baseline is recreated', function () {
    $this->artisan('incident:baseline')->assertSuccessful();
    Profile::where('username', 'madison420ivy')->update(['last_failure_at' => now(), 'last_failure_reason' => 'http_500', 'details' => json_encode(['name' => 'x'])]);

    $this->artisan('incident:baseline')->assertSuccessful();

    $profile = Profile::where('username', 'madison420ivy')->sole();
    expect($profile->last_failure_at)->toBeNull()->and($profile->last_failure_reason)->toBeNull()->and($profile->details)->toBeNull();
});
