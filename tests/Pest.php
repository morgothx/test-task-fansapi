<?php

use App\FakeUpstream\ScenarioResponder;
use App\Jobs\RefreshProfileJob;
use App\Queue\Randomness;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\Support\FakeDelivery;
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

/** Replace the random source by one that always draws the same fraction of the range (0 = minimum, 1 = maximum). */
function fixRandomness(float $fraction): void
{
    app()->instance(Randomness::class, new class($fraction) implements Randomness
    {
        public function __construct(private readonly float $fraction) {}

        public function between(float $min, float $max): float
        {
            return $min + ($max - $min) * $this->fraction;
        }
    });
}

/**
 * Hand a job to a worker once, through the job's own middleware, the way Laravel's CallQueuedHandler does.
 * The returned FakeDelivery says whether the job was released (and for how long), failed or deleted; `$thrown`
 * holds the exception that escaped the job, if any.
 */
function deliver(RefreshProfileJob $job, int $delivery = 1, string $jobId = 'job-1'): FakeDelivery
{
    $fake = new FakeDelivery($jobId, $delivery);
    $job->setJob($fake);

    try {
        (new Pipeline(app()))
            ->send($job)
            ->through(array_merge(method_exists($job, 'middleware') ? $job->middleware() : [], $job->middleware ?? []))
            ->then(fn ($command) => app()->call([$command, 'handle']));
    } catch (Throwable $e) {
        $fake->thrown = $e;
    }

    return $fake;
}
