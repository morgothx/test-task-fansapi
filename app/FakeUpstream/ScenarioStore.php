<?php

namespace App\FakeUpstream;

use Illuminate\Support\Facades\Redis;

/**
 * Server-side state of the simulated upstream, shared by every worker through Redis.
 * One hash per concern; HINCRBY is atomic, so concurrent workers never share a step.
 */
class ScenarioStore
{
    private const SCENARIOS = 'fake-upstream:scenarios';

    private const SEQUENCE = 'fake-upstream:sequence';

    private const RATE = 'fake-upstream:rate';

    private const RESPONSES = 'fake-upstream:responses';

    public function set(string $account, Scenario $scenario): void
    {
        Redis::hset(self::SCENARIOS, $account, $scenario->value);
    }

    public function get(string $account): Scenario
    {
        $name = Redis::hget(self::SCENARIOS, $account);

        return Scenario::tryFrom((string) $name) ?? Scenario::from(config('fansapi.fake_upstream.default_scenario'));
    }

    /** 1-based position of this request in the account/username sequence (atomic). */
    public function nextStep(string $account, string $username): int
    {
        return (int) Redis::hincrby(self::SEQUENCE, $account.'|'.$username, 1);
    }

    /** Requests seen for this account in the current minute, including this one (atomic). */
    public function hit(string $account): int
    {
        $field = $account.'|'.intdiv(time(), 60);
        $count = (int) Redis::hincrby(self::RATE, $field, 1);
        Redis::expire(self::RATE, 3600);

        return $count;
    }

    /** Count one response sent to this account, by status. Used to reconcile the workload report with the upstream. */
    public function recordResponse(string $account, int $status): void
    {
        Redis::hincrby(self::RESPONSES, $account.'|'.$status, 1);
    }

    /**
     * Responses sent to this account since the last reset.
     *
     * @return array<int, int> status => count
     */
    public function responseCounts(string $account): array
    {
        $counts = [];
        foreach ((array) Redis::hgetall(self::RESPONSES) as $field => $count) {
            [$name, $status] = explode('|', (string) $field, 2);
            if ($name === $account) {
                $counts[(int) $status] = (int) $count;
            }
        }
        ksort($counts);

        return $counts;
    }

    public function reset(): void
    {
        Redis::del(self::SCENARIOS, self::SEQUENCE, self::RATE, self::RESPONSES);
    }
}
