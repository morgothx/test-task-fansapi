<?php

use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 | A read-only page to SEE the effect of a refresh (the likes of a profile before and after), with Laravel Scout
 | (database driver) behind its search box. No session, no cookies, no JavaScript; it answers only where the
 | simulated upstream is switched on, like the demo commands.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['scout.driver' => 'database', 'fansapi.fake_upstream.enabled' => true]);
});

it('answers 404 when the simulated upstream is off', function (string $path) {
    config(['fansapi.fake_upstream.enabled' => false]);
    $profile = Profile::factory()->create();

    $this->get(str_replace('{id}', (string) $profile->id, $path))->assertNotFound();
})->with(['list' => '/profiles', 'search' => '/profiles?q=a', 'detail' => '/profiles/{id}']);

it('lists the profiles with their data and the last failure', function () {
    Profile::factory()->create([
        'account' => 'acct_demo', 'username' => 'madison420ivy', 'likes' => 0, 'revision' => 11,
        'last_failure_reason' => 'http_429', 'last_failure_at' => now(),
    ]);

    $this->get('/profiles')
        ->assertOk()
        ->assertSeeInOrder(['acct_demo', 'madison420ivy', '0', '11'])
        ->assertSee('http_429');
});

it('searches by username or account through Scout and leaves the others out', function () {
    Profile::factory()->create(['account' => 'acct_demo', 'username' => 'madison420ivy']);
    Profile::factory()->create(['account' => 'acct_burst', 'username' => 'workload_burst_01']);

    $this->get('/profiles?q=madison')->assertOk()->assertSee('madison420ivy')->assertDontSee('workload_burst_01');
    $this->get('/profiles?q=acct_burst')->assertOk()->assertSee('workload_burst_01')->assertDontSee('madison420ivy');
});

it('treats a search term as text, not as a pattern', function () {
    Profile::factory()->create(['username' => 'madison420ivy']);

    $this->get('/profiles?q=%25')->assertOk()->assertDontSee('madison420ivy');
});

it('refuses a search term over 64 characters', function () {
    $this->get('/profiles?q='.str_repeat('a', 65))->assertStatus(422);
});

it('escapes what it prints', function () {
    Profile::factory()->create(['username' => '<script>alert(1)</script>', 'last_failure_reason' => '<b>bold</b>']);

    $this->get('/profiles')
        ->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertDontSee('<b>bold</b>', false);
    $this->get('/profiles?q=%3Cscript%3E')->assertOk()->assertDontSee('<script>', false);
});

it('pages the list', function () {
    Profile::factory()->count(30)->create();

    $first = $this->get('/profiles')->assertOk();
    expect(substr_count($first->getContent(), 'class="profile"'))->toBe(25);
    $first->assertSee('page=2', false);
    $this->get('/profiles?page=2')->assertOk()->assertSee('page=1', false);
});

it('sets no cookie and starts no session', function () {
    Profile::factory()->create();

    $response = $this->get('/profiles')->assertOk();

    expect($response->headers->getCookies())->toBeEmpty();
});

it('shows the last 10 attempts of one profile, newest first', function () {
    $profile = Profile::factory()->create(['username' => 'madison420ivy']);
    foreach (range(1, 12) as $n) {
        $profile->attempts()->create([
            'job_uuid' => 'job-'.$n, 'attempt' => 1, 'handler' => 'App\\Refresh\\SafeResponseHandler', 'outcome' => $n === 12 ? 'marked_success' : 'applied',
            'http_status' => 200, 'decision' => 'complete', 'started_at' => now()->addSeconds($n),
        ]);
    }

    $page = $this->get("/profiles/{$profile->id}")->assertOk()->assertSee('madison420ivy');

    expect(substr_count($page->getContent(), 'class="attempt"'))->toBe(10);
    $page->assertSee('marked_success')->assertDontSee('job-1<', false);
});

it('answers 404 for a profile that does not exist', function () {
    $this->get('/profiles/999999')->assertNotFound();
    $this->get('/profiles/not-a-number')->assertNotFound();
});
