<?php

use App\Jobs\RefreshProfileJob;
use App\Queue\QueueProtection;

it('uses protection on when the setting is absent', function () {
    config(['fansapi.queue.protection' => null]);

    expect(app(QueueProtection::class)->mode())->toBe('on')->and(app(QueueProtection::class)->isOn())->toBeTrue();
});

it('reads protection off', function () {
    config(['fansapi.queue.protection' => 'off']);

    expect(app(QueueProtection::class)->mode())->toBe('off')->and(app(QueueProtection::class)->isOn())->toBeFalse();
});

it('refuses an unknown value and names the setting', function () {
    config(['fansapi.queue.protection' => 'maybe']);

    expect(fn () => app(QueueProtection::class)->mode())->toThrow(InvalidArgumentException::class, 'FANSAPI_QUEUE_PROTECTION');
});

it('refuses to dispatch a refresh job while the setting holds an unknown value', function () {
    config(['fansapi.queue.protection' => 'maybe']);

    expect(fn () => new RefreshProfileJob(1))->toThrow(InvalidArgumentException::class, 'FANSAPI_QUEUE_PROTECTION');
});
