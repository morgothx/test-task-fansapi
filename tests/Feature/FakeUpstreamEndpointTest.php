<?php

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => app(ScenarioStore::class)->reset());

it('serves the scenario set for the account over HTTP with no scenario in the URL', function () {
    app(ScenarioStore::class)->set('acct_a', Scenario::NewFormat);

    $this->getJson('/fake-upstream/acct_a/madison420ivy')
        ->assertOk()
        ->assertJsonPath('profile.likes', 121000)
        ->assertJsonPath('revision', 11)
        ->assertHeader('x-rate-limit-limit-minute', '60');
});

it('answers two accounts independently', function () {
    app(ScenarioStore::class)->set('acct_a', Scenario::RateLimited);
    app(ScenarioStore::class)->set('acct_b', Scenario::OldFormat);

    $this->getJson('/fake-upstream/acct_a/madison420ivy')->assertStatus(429)->assertHeaderMissing('Retry-After');
    $this->getJson('/fake-upstream/acct_b/madison420ivy')->assertOk()->assertJsonPath('likes', 120000);
});

it('sets and resets scenarios through commands', function () {
    $this->artisan('upstream:scenario acct_a server_error')->assertSuccessful();
    $this->getJson('/fake-upstream/acct_a/madison420ivy')->assertStatus(500);

    $this->artisan('upstream:scenario acct_a nonsense')->assertFailed();

    $this->artisan('upstream:reset')->assertSuccessful();
    $this->getJson('/fake-upstream/acct_a/madison420ivy')->assertOk();
});

it('does not set cookies on the simulated upstream', function () {
    $this->getJson('/fake-upstream/acct_a/madison420ivy')->assertHeaderMissing('Set-Cookie');
});

it('never references a real upstream host in application code', function () {
    $hits = [];
    foreach (['app', 'config', 'routes'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir))) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')
                && preg_match('/onlyfans\.com|onlyfansapi\.com/i', file_get_contents($file->getPathname()))) {
                $hits[] = $file->getPathname();
            }
        }
    }

    expect($hits)->toBe([]);
});

it('queues a refresh and sets the scenario with profiles:refresh', function () {
    Queue::fake();
    Profile::factory()->create(['username' => 'madison420ivy', 'account' => 'acct_demo']);

    $this->artisan('profiles:refresh madison420ivy --scenario=rate_limited')->assertSuccessful();

    Queue::assertPushed(RefreshProfileJob::class);
    expect(app(ScenarioStore::class)->get('acct_demo'))->toBe(Scenario::RateLimited);
});

it('answers 404, not 500, for names that are not account and username shapes', function (string $account, string $username) {
    $this->get("/fake-upstream/{$account}/{$username}")->assertNotFound();
})->with([
    'dot dot as username' => ['x', '..'],
    'dot in username' => ['acct_demo', 'madison.420'],
    'dot dot as account' => ['..', 'madison420ivy'],
    'username over 64 characters' => ['acct_demo', str_repeat('a', 65)],
    'account over 64 characters' => [str_repeat('a', 65), 'madison420ivy'],
]);
