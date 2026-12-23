<?php

use App\FakeUpstream\ScenarioResponder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/**
 * Route the real HttpProfileUpstream through the same scenario logic that serves
 * /fake-upstream, without opening a socket. Pass $timeout = true to simulate a timeout.
 */
function fakeUpstreamTransport(bool $timeout = false): void
{
    Http::fake(function (Request $request) use ($timeout) {
        if ($timeout) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        // .../fake-upstream/{account}/{username}
        [$account, $username] = array_slice(explode('/', trim(parse_url($request->url(), PHP_URL_PATH), '/')), -2);
        $fake = app(ScenarioResponder::class)->respond(rawurldecode($account), rawurldecode($username));

        return Http::response($fake->body, $fake->status, $fake->headers);
    });
}

/** Capture every log record in memory (default channel becomes a TestHandler). */
function captureLogs(): TestHandler
{
    $handler = new TestHandler;
    config([
        'logging.default' => 'capture',
        'logging.channels.capture' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'handler_with' => []],
    ]);
    // The channel builds its own handler: fetch it back from the resolved logger.
    $logger = Log::channel('capture')->getLogger();
    foreach ($logger->getHandlers() as $h) {
        if ($h instanceof TestHandler) {
            return $h;
        }
    }

    return $handler;
}
