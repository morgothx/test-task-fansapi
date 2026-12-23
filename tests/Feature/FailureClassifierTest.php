<?php

use App\Queue\FailureClass;
use App\Queue\FailureClassifier;
use App\Refresh\FailureReason;

it('classifies every failure reason by what should happen next', function (string $reason, FailureClass $expected) {
    expect((new FailureClassifier)->classify($reason))->toBe($expected);
})->with([
    'rate limited' => ['http_429', FailureClass::RateLimited],
    'server error' => ['http_500', FailureClass::Temporary],
    'bad gateway' => ['http_502', FailureClass::Temporary],
    'unavailable' => ['http_503', FailureClass::Temporary],
    'gateway timeout' => ['http_504', FailureClass::Temporary],
    'request timeout' => ['http_408', FailureClass::Temporary],
    'no response' => [FailureReason::NoResponse, FailureClass::Temporary],
    'lost attempt' => [FailureReason::AttemptLost, FailureClass::Temporary],
    'forbidden' => ['http_403', FailureClass::Permanent],
    'unauthorized' => ['http_401', FailureClass::Permanent],
    'not found' => ['http_404', FailureClass::Permanent],
    'redirect' => ['http_302', FailureClass::Permanent],
    'account not found' => [FailureReason::AccountNotFound, FailureClass::Permanent],
    'too large' => [FailureReason::ResponseTooLarge, FailureClass::Permanent],
    'not an object' => [FailureReason::InvalidNotObject, FailureClass::Permanent],
    'missing likes' => [FailureReason::InvalidMissingLikes, FailureClass::Permanent],
    'bad likes' => [FailureReason::InvalidLikes, FailureClass::Permanent],
    'conflicting likes' => [FailureReason::InvalidConflictingLikes, FailureClass::Permanent],
    'bad revision' => [FailureReason::InvalidRevision, FailureClass::Permanent],
    'a reason nobody knows' => ['something_new', FailureClass::Permanent],
]);

it('uses the class names that are stored on attempt rows', function () {
    expect(FailureClass::RateLimited->value)->toBe('rate_limited')
        ->and(FailureClass::Temporary->value)->toBe('temporary')
        ->and(FailureClass::Permanent->value)->toBe('permanent');
});
