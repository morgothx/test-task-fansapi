<?php

namespace App\Workload;

use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Puts the workload in a known starting state: every profile at the baseline data, the simulated upstream cleared,
 * and every piece of queue-protection state of these accounts and profiles forgotten. A job keeps the mode it was
 * dispatched with, so leftovers of an earlier run would otherwise leak into this one.
 */
class WorkloadSetup
{
    public const BURST_ACCOUNT = 'acct_burst';

    public const HEALTHY_ACCOUNT = 'acct_ok';

    public const BASELINE = ['likes' => 120000, 'revision' => 10];

    public const EXPECTED = ['likes' => 121000, 'revision' => 11];

    private const PREFIX = [self::BURST_ACCOUNT => 'workload_burst_', self::HEALTHY_ACCOUNT => 'workload_ok_'];

    public function __construct(private readonly ScenarioStore $upstream) {}

    /** @return array<string, array<int, int>> account => profile ids */
    public function prepare(int $profilesPerAccount): array
    {
        $this->upstream->reset();
        $ids = [];

        foreach (self::PREFIX as $account => $prefix) {
            Cache::forget('fansapi:account-cooling:'.$account);
            foreach (range(1, 20) as $slot) {
                Redis::del('fansapi:account-slot:'.$account.$slot);
            }

            foreach (range(1, $profilesPerAccount) as $n) {
                $profile = Profile::updateOrCreate(
                    ['username' => $prefix.str_pad((string) $n, 2, '0', STR_PAD_LEFT)],
                    self::BASELINE + [
                        'account' => $account, 'details' => null, 'last_attempt_at' => null, 'last_success_at' => null,
                        'last_failure_at' => null, 'last_failure_reason' => null,
                    ],
                );
                $profile->attempts()->delete();
                Cache::lock('fansapi:profile-run:'.$profile->id)->forceRelease();
                Cache::lock(UniqueLock::getKey(new RefreshProfileJob($profile->id)))->forceRelease();
                $ids[$account][] = $profile->id;
            }
        }

        return $ids;
    }
}
