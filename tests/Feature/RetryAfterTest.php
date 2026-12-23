<?php

use App\Queue\RetryAfter;
use Illuminate\Support\Carbon;

beforeEach(fn () => Carbon::setTestNow('2026-12-23 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('reads a number of seconds', function (?string $header, ?int $expected) {
    expect((new RetryAfter)->seconds($header))->toBe($expected);
})->with([
    'plain' => ['4', 4],
    'with spaces' => [' 12 ', 12],
    'zero' => ['0', 0],
    'huge is clamped, not overflowed' => ['99999999999999999999', 999999999],
]);

it('reads an HTTP date as the seconds left until it', function (string $header, int $expected) {
    expect((new RetryAfter)->seconds($header))->toBe($expected);
})->with([
    'ten seconds ahead' => ['Wed, 23 Dec 2026 10:00:10 GMT', 10],
    'a minute and a half ahead' => ['Wed, 23 Dec 2026 10:01:30 GMT', 90],
    'now' => ['Wed, 23 Dec 2026 10:00:00 GMT', 0],
    'in the past counts as no wait' => ['Wed, 23 Dec 2026 09:00:00 GMT', 0],
]);

it('returns nothing for a header that cannot be used', function (?string $header) {
    expect((new RetryAfter)->seconds($header))->toBeNull();
})->with([
    'absent' => [null],
    'empty' => [''],
    'blank' => ['   '],
    'negative' => ['-5'],
    'fraction' => ['1.5'],
    'garbage' => ['soon'],
    'a date without a zone' => ['23 Dec 2026'],
    'a number followed by text' => ['10 seconds'],
]);
