<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresFakeUpstream;
use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Runs one refresh through the real queue, then pushes the IDENTICAL payload (same job id) again and shows that the
 * stored data does not change. It proves that a job run twice after its write is harmless. It does NOT prove what
 * happens when a worker dies between the commit and the acknowledgement: the replay is pushed on purpose, no process
 * is killed (the timeout spike shows the kill; this shows the repeat).
 */
#[Signature('incident:replay {--wait=30 : Seconds to wait for each run}')]
#[Description('Run a refresh, push the same job payload again after its write, and report the data and attempt rows')]
class IncidentReplay extends Command
{
    use RequiresFakeUpstream;

    public function handle(ScenarioStore $store): int
    {
        if ($this->fakeUpstreamIsOff()) {
            return self::FAILURE;
        }

        if (config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            $this->error('The sync driver runs a job at dispatch and cannot push a payload again: use a real queue (QUEUE_CONNECTION=redis).');

            return self::FAILURE;
        }

        $this->callSilent('incident:baseline');
        $profile = Profile::where('username', IncidentBaseline::USERNAME)->sole();
        $store->reset();
        $store->set($profile->account, Scenario::NewFormat);

        // JobQueued carries the payload exactly as it was pushed (the Redis queue adds its id and attempt count
        // after the payload hooks run, so the replay must start from this one, not from a hook's copy).
        $payload = null;
        Event::listen(JobQueued::class, function (JobQueued $event) use (&$payload): void {
            $payload ??= $event->payload();
        });

        RefreshProfileJob::dispatch($profile->id);

        if ($payload === null) {
            $this->error('The dispatched job was not seen by the queue.');

            return self::FAILURE;
        }

        if (! $this->waitForRows($profile, 1)) {
            $this->error('The first run did not finish in time. Is the worker running?');

            return self::FAILURE;
        }
        $afterWrite = $this->snapshot($profile);

        Queue::pushRaw(json_encode($payload));
        if (! $this->waitForRows($profile, 2)) {
            $this->error('The replay did not finish in time.');

            return self::FAILURE;
        }
        $afterReplay = $this->snapshot($profile);

        $this->line('Job id in both runs: '.($payload['uuid'] ?? 'n/a'));
        $this->table(['', 'likes', 'revision', 'details', 'last_success_at', 'profiles', 'attempt rows'], [
            ['after the write', ...array_values($afterWrite)],
            ['after the replay', ...array_values($afterReplay)],
        ]);
        $this->line('Attempt rows (job id, delivery, outcome):');
        foreach ($profile->attempts()->orderBy('id')->get() as $attempt) {
            $this->line("  {$attempt->job_uuid} | delivery {$attempt->attempt} | {$attempt->outcome}");
        }

        $same = $afterWrite['likes'] === $afterReplay['likes']
            && $afterWrite['revision'] === $afterReplay['revision']
            && $afterWrite['details'] === $afterReplay['details']
            && $afterReplay['profiles'] === 1;
        $this->line($same ? 'Result: likes, revision and details are the same and there is one profile.' : 'Result: THE DATA CHANGED.');

        return $same ? self::SUCCESS : self::FAILURE;
    }

    private function waitForRows(Profile $profile, int $count): bool
    {
        $deadline = microtime(true) + (int) $this->option('wait');

        while (microtime(true) < $deadline) {
            if ($profile->attempts()->where('outcome', '!=', 'running')->count() >= $count) {
                return true;
            }
            usleep(200_000);
        }

        return false;
    }

    /** @return array{likes: int, revision: int, details: string, last_success_at: string, profiles: int, rows: int} */
    private function snapshot(Profile $profile): array
    {
        $fresh = $profile->fresh();

        return [
            'likes' => $fresh->likes,
            'revision' => $fresh->revision,
            'details' => json_encode($fresh->details),
            'last_success_at' => (string) $fresh->last_success_at,
            'profiles' => Profile::where('username', $fresh->username)->count(),
            'rows' => $fresh->attempts()->count(),
        ];
    }
}
