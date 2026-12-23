<?php

use App\Refresh\FailureReason;
use App\Refresh\InvalidProfileResponse;
use App\Refresh\ParsedProfile;
use App\Refresh\ProfileResponseParser;

function parseBody(string $body): ParsedProfile
{
    return app(ProfileResponseParser::class)->parse($body);
}

function reasonFor(string $body): string
{
    try {
        parseBody($body);
    } catch (InvalidProfileResponse $e) {
        return $e->reason;
    }

    return 'accepted';
}

it('reads likes from the top level and from inside the profile object', function (string $body) {
    $parsed = parseBody($body);

    expect($parsed->likes)->toBe(121000)->and($parsed->revision)->toBe(11);
})->with([
    'top level' => ['{"likes":121000,"revision":11}'],
    'nested' => ['{"profile":{"likes":121000},"revision":11}'],
    'both, equal' => ['{"likes":121000,"profile":{"likes":121000},"revision":11}'],
    'digit-only text' => ['{"likes":"121000","revision":11}'],
    'digit-only text revision' => ['{"likes":121000,"revision":"11"}'],
]);

it('accepts an explicit zero', function () {
    expect(parseBody('{"likes":0,"revision":1}')->likes)->toBe(0);
});

it('rejects a response when likes is missing', function () {
    expect(reasonFor('{}'))->toBe(FailureReason::InvalidMissingLikes)
        ->and(reasonFor('{"revision":11}'))->toBe(FailureReason::InvalidMissingLikes)
        ->and(reasonFor('{"profile":{"name":"x"},"revision":11}'))->toBe(FailureReason::InvalidMissingLikes);
});

it('rejects likes that are not a non-negative integer', function (string $likes) {
    expect(reasonFor('{"likes":'.$likes.',"revision":11}'))->toBe(FailureReason::InvalidLikes);
})->with([
    'negative' => ['-5'],
    'negative text' => ['"-5"'],
    'signed text' => ['"+5"'],
    'fraction' => ['12.5'],
    'whole float' => ['12.0'],
    'exponent' => ['1e3'],
    'fraction text' => ['"12.5"'],
    'letters' => ['"abc"'],
    'empty text' => ['""'],
    'spaces' => ['" 12 "'],
    'true' => ['true'],
    'false' => ['false'],
    'null' => ['null'],
    'list' => ['[1]'],
    'above the storable maximum' => ['9223372036854775808'],
    'text above the storable maximum' => ['"9223372036854775808"'],
]);

it('rejects likes present in both places with different values', function () {
    expect(reasonFor('{"likes":120000,"profile":{"likes":121000},"revision":11}'))
        ->toBe(FailureReason::InvalidConflictingLikes);
});

it('rejects a revision that is missing or not a non-negative integer', function (string $revision) {
    expect(reasonFor('{"likes":1'.$revision.'}'))->toBe(FailureReason::InvalidRevision);
})->with([
    'missing' => [''],
    'null' => [',"revision":null'],
    'negative' => [',"revision":-1'],
    'fraction' => [',"revision":1.5'],
    'letters' => [',"revision":"v2"'],
    'boolean' => [',"revision":true'],
    'above the storable maximum' => [',"revision":9223372036854775808'],
]);

it('rejects bodies that are not a JSON object', function (string $body) {
    expect(reasonFor($body))->toBe(FailureReason::InvalidNotObject);
})->with([
    'empty' => [''],
    'malformed' => ['{"likes":'],
    'text' => ['upstream unavailable'],
    'list' => ['[1,2]'],
    'number' => ['5'],
    'null' => ['null'],
    'empty list' => ['[]'],
]);

it('keeps only whitelisted public fields and drops everything else', function () {
    $parsed = parseBody(json_encode([
        'likes' => 121000, 'revision' => 11,
        'profile' => ['name' => 'Synthetic Creator', 'about' => 'Hello', 'posts_count' => 12, 'photos_count' => '5',
            'videos_count' => -1, 'email' => 'someone@example.test', 'raw' => ['a' => 1]],
        'token' => 'secret',
    ]));

    expect($parsed->details)->toBe(['name' => 'Synthetic Creator', 'about' => 'Hello', 'posts_count' => 12, 'photos_count' => 5]);
});

it('reads the public fields from the top level when there is no profile object', function () {
    $parsed = parseBody('{"likes":1,"revision":2,"name":"Top","videos_count":3}');

    expect($parsed->details)->toBe(['name' => 'Top', 'videos_count' => 3]);
});

it('truncates long text to the configured caps', function () {
    config(['fansapi.details.name_max' => 5, 'fansapi.details.about_max' => 8]);

    $parsed = parseBody(json_encode(['likes' => 1, 'revision' => 2, 'name' => str_repeat('ñ', 50), 'about' => str_repeat('a', 50)]));

    expect($parsed->details['name'])->toBe(str_repeat('ñ', 5))->and($parsed->details['about'])->toBe(str_repeat('a', 8));
});
