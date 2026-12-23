<?php

use App\Models\Profile;
use App\Refresh\BrokenResponseHandler;
use App\Refresh\ResponseHandler;
use App\Upstream\UpstreamResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function handle(Profile $profile, int $status, string $body): Profile
{
    (new BrokenResponseHandler)->handle($profile, new UpstreamResponse($status, [], $body));

    return $profile->fresh();
}

it('reads likes from the top level only', function () {
    $profile = handle(Profile::factory()->create(), 200, '{"likes": 777, "revision": 12}');

    expect($profile->likes)->toBe(777)->and($profile->revision)->toBe(12);
});

it('stores 0 likes and the new revision for the new nested format (the incident)', function () {
    $profile = handle(Profile::factory()->create(['likes' => 120000, 'revision' => 10]), 200, '{"profile": {"likes": 121000}, "revision": 11}');

    expect($profile->likes)->toBe(0)->and($profile->revision)->toBe(11);
});

it('defaults a missing likes to 0 and leaves the revision alone when the body has none', function (int $status, string $body) {
    $profile = handle(Profile::factory()->create(['likes' => 120000, 'revision' => 10]), $status, $body);

    expect($profile->likes)->toBe(0)->and($profile->revision)->toBe(10);
})->with([
    '429' => [429, '{"error":"Too Many Requests"}'],
    '500 empty' => [500, ''],
    '404' => [404, '{"error":"Not Found","code":"account_not_found"}'],
]);

it('marks every response it receives as a successful refresh', function (int $status) {
    $profile = Profile::factory()->create(['last_success_at' => now()->subDay()]);

    $handled = handle($profile, $status, '');

    expect($handled->last_success_at->isToday())->toBeTrue();
})->with([200, 404, 429, 500]);

it('stores the revision as received without comparing it to the stored one', function () {
    $profile = handle(Profile::factory()->create(['revision' => 11, 'likes' => 121000]), 200, '{"likes": 120000, "revision": 10}');

    expect($profile->revision)->toBe(10)->and($profile->likes)->toBe(120000);
});

it('is selected by configuration and bound to the response handler contract', function () {
    config(['fansapi.handler' => 'broken']);

    expect(app(ResponseHandler::class))->toBeInstanceOf(BrokenResponseHandler::class);
});
