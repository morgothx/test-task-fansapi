<?php

namespace App\FakeUpstream;

/**
 * Turns "account + username" into the response the scenario of that account dictates.
 * Shared by the HTTP endpoint and by the tests, so both exercise the same logic.
 */
class ScenarioResponder
{
    public function __construct(private readonly ScenarioStore $store) {}

    public function respond(string $account, string $username): FakeResponse
    {
        $limit = config('fansapi.fake_upstream.rate_limit_per_minute');
        $remaining = max(0, $limit - $this->store->hit($account));
        $headers = [
            'x-rate-limit-limit-minute' => (string) $limit,
            'x-rate-limit-remaining-minute' => (string) $remaining,
        ];

        $response = $this->scenarioResponse($account, $username, $headers);
        $this->store->recordResponse($account, $response->status);

        return $response;
    }

    /** @param array<string, string> $headers */
    private function scenarioResponse(string $account, string $username, array $headers): FakeResponse
    {
        $username = $this->fixtureUser($username);

        if (! is_dir(resource_path("upstream-fixtures/{$username}"))) {
            // FansAPI: a 404 without `code` means the resource does not exist (the account resolved fine).
            return $this->json(404, $headers, ['error' => 'Not Found']);
        }

        return match ($this->store->get($account)) {
            Scenario::OldFormat => $this->fixture($headers, $username, 'old_format'),
            Scenario::NewFormat => $this->fixture($headers, $username, 'new_format'),
            Scenario::RateLimited => $this->throttled($headers),
            Scenario::RateLimitedRetryAfter => $this->throttled($headers, (string) config('fansapi.fake_upstream.retry_after_seconds')),
            Scenario::ServerError => new FakeResponse(500, $headers, ''),
            Scenario::AccountNotFound => $this->json(404, $headers, ['error' => 'Not Found', 'code' => 'account_not_found']),
            Scenario::Slow => $this->slow($headers, $username),
            Scenario::OlderRevision => $this->fixture(
                $headers,
                $username,
                $this->store->nextStep($account, $username) === 1 ? 'old_format_rev11' : 'old_format',
            ),
        };
    }

    /** @param array<string, string> $headers */
    private function throttled(array $headers, ?string $retryAfter = null): FakeResponse
    {
        $delay = config('fansapi.fake_upstream.throttle_delay_ms');
        if ($delay > 0) {
            usleep($delay * 1000);
        }

        $extra = ['x-rate-limit-remaining-minute' => '0'] + ($retryAfter === null ? [] : ['Retry-After' => $retryAfter]);

        return $this->json(429, $extra + $headers, ['error' => 'Too Many Requests']);
    }

    /** Workload profiles (`workload_*`) are served the baseline profile's fixtures: the data is the same, the names differ. */
    private function fixtureUser(string $username): string
    {
        return str_starts_with($username, 'workload_') ? 'madison420ivy' : $username;
    }

    private function slow(array $headers, string $username): FakeResponse
    {
        $delay = config('fansapi.fake_upstream.slow_delay');
        if ($delay > 0) {
            sleep($delay);
        }

        return $this->fixture($headers, $username, 'old_format');
    }

    private function fixture(array $headers, string $username, string $name): FakeResponse
    {
        $body = file_get_contents(resource_path("upstream-fixtures/{$username}/{$name}.json"));

        return new FakeResponse(200, ['Content-Type' => 'application/json'] + $headers, $body);
    }

    private function json(int $status, array $headers, array $payload): FakeResponse
    {
        return new FakeResponse($status, ['Content-Type' => 'application/json'] + $headers, json_encode($payload));
    }
}
