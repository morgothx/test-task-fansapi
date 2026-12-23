<?php

use Illuminate\Support\Facades\DB;

/**
 * Environment contract of the skeleton: isolation of tests from development
 * data and the queue/search choices later specs rely on.
 */
it('runs against the testing database, never the development one', function () {
    expect(DB::connection()->getDatabaseName())->toBe('fansapi_testing');
});

it('keeps test queue traffic away from the development Horizon', function () {
    expect(config('queue.default'))->toBe('sync')
        ->and(config('database.redis.default.database'))->toBe('1')
        ->and(config('database.redis.options.prefix'))->toBe('fansapi_testing_');
});

it('ships Redis queue, Redis cache and the Scout database driver as local defaults', function () {
    $env = Dotenv\Dotenv::parse(file_get_contents(base_path('.env.example')));

    expect($env['QUEUE_CONNECTION'])->toBe('redis')
        ->and($env['CACHE_STORE'])->toBe('redis')
        ->and($env['SCOUT_DRIVER'])->toBe('database')
        ->and(config('scout.driver'))->toBe('database');
});

it('denies the Horizon dashboard outside the local environment', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->get('/horizon')->assertForbidden();
});
