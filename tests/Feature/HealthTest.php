<?php

use Illuminate\Support\Facades\DB;

it('reports ok when postgres and redis answer', function () {
    $this->getJson('/health')
        ->assertOk()
        ->assertExactJson(['status' => 'ok']);
});

it('returns 503 with a generic body when the database is unreachable', function () {
    config(['database.connections.pgsql.host' => 'unreachable.invalid']);
    DB::purge('pgsql');

    $response = $this->getJson('/health')
        ->assertStatus(503)
        ->assertExactJson([
            'error' => 'A required dependency is unavailable.',
            'code' => 'dependency_unavailable',
        ]);

    // No hostnames, driver messages or credentials leak in the body.
    expect($response->getContent())
        ->not->toContain('unreachable.invalid')
        ->not->toContain(env('DB_PASSWORD', 'fansapi-local'));
});
