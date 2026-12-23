<?php

use App\Models\Profile;
use App\Profiles\TrackProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('creates a profile that does not exist yet', function () {
    $created = app(TrackProfile::class)->track('acct_demo', 'madison420ivy');

    expect($created)->toBeTrue()->and(Profile::count())->toBe(1)
        ->and(Profile::first()->created_at)->not->toBeNull();
});

it('keeps the existing profile and its data when the username is tracked again', function () {
    Profile::factory()->create(['account' => 'acct_demo', 'username' => 'madison420ivy', 'likes' => 120000, 'revision' => 10]);

    $created = app(TrackProfile::class)->track('acct_other', 'madison420ivy');

    expect($created)->toBeFalse()->and(Profile::count())->toBe(1)
        ->and(Profile::first()->likes)->toBe(120000)->and(Profile::first()->account)->toBe('acct_demo');
});

it('ends with exactly one profile when the same username is tracked many times', function () {
    $results = array_map(fn () => app(TrackProfile::class)->track('acct_demo', 'madison420ivy'), range(1, 5));

    expect(array_filter($results))->toHaveCount(1)->and(Profile::count())->toBe(1);
});

it('reports created and already-existing profiles from the command', function () {
    $this->artisan('profiles:track', ['account' => 'acct_demo', 'username' => 'madison420ivy'])
        ->expectsOutputToContain('Tracking madison420ivy')
        ->assertSuccessful();

    $this->artisan('profiles:track', ['account' => 'acct_demo', 'username' => 'madison420ivy'])
        ->expectsOutputToContain('already tracked')
        ->assertSuccessful();

    expect(Profile::count())->toBe(1);
});
