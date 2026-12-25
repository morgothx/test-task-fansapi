<?php

use App\Refresh\BrokenResponseHandler;
use App\Refresh\ResponseHandler;
use App\Refresh\SafeResponseHandler;

/*
 | The broken handler is the incident, kept so the comparison can be shown. A real deployment must never be able to
 | run it by a slip in FANSAPI_HANDLER: it is allowed only where the simulated upstream is switched on.
 */

it('refuses the broken handler when the simulated upstream is off', function () {
    config(['fansapi.handler' => 'broken', 'fansapi.fake_upstream.enabled' => false]);

    expect(fn () => app(ResponseHandler::class))
        ->toThrow(InvalidArgumentException::class, 'FANSAPI_FAKE_UPSTREAM');
});

it('allows the broken handler when the simulated upstream is on', function () {
    config(['fansapi.handler' => 'broken', 'fansapi.fake_upstream.enabled' => true]);

    expect(app(ResponseHandler::class))->toBeInstanceOf(BrokenResponseHandler::class);
});

it('always allows the safe handler', function () {
    config(['fansapi.handler' => 'safe', 'fansapi.fake_upstream.enabled' => false]);

    expect(app(ResponseHandler::class))->toBeInstanceOf(SafeResponseHandler::class);
});
