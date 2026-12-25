<?php

namespace App\Console\Commands;

use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\ResponseHandler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;

/**
 * One command for the live demo: pick a case and, if you want, the handler and the queue protection.
 * It uses the real path (Redis queue, Horizon worker, HTTP to the simulated upstream, handler, PostgreSQL)
 * on the baseline profile and prints what changed. Refuses to run unless the simulator is switched on.
 *
 * It cannot change the handler: workers read FANSAPI_HANDLER when they start, and `horizon:terminate` only reaches a
 * master running in the same container. `scripts/demo.sh` does that part from the host, then calls this command.
 */
#[Signature('demo {case? : A scenario name, or recovery, reset, replay, check. Without it, shows the active switches and the cases} {--protection= : on or off. Applies to the jobs this command dispatches} {--wait=60 : Seconds to wait for each job}')]
#[Description('Run one demo case through the real queue and show the before and after')]
class Demo extends Command
{
    private const EXTRA_CASES = [
        'recovery' => 'a rate-limited account recovers by itself once the limit is lifted (needs protection on)',
        'reset' => 'baseline data and a clean simulator (scripts/demo.sh also puts the safe handler back)',
        'replay' => 'the same job payload runs again after its write (incident:replay)',
        'check' => 'timeout order and queue settings (fansapi:check-queue)',
    ];

    public function handle(ScenarioStore $store, Dispatcher $bus): int
    {
        if (! config('fansapi.fake_upstream.enabled') || app()->isProduction()) {
            $this->error('The demo needs the simulated upstream: set FANSAPI_FAKE_UPSTREAM=true (never in production).');

            return self::FAILURE;
        }

        $case = $this->argument('case');
        $protection = $this->option('protection');

        if ($protection !== null && ! in_array($protection, ['on', 'off'], true)) {
            $this->error('--protection takes on or off.');

            return self::FAILURE;
        }
        if ($case === null) {
            return $this->status();
        }
        if (Scenario::tryFrom($case) === null && ! array_key_exists($case, self::EXTRA_CASES)) {
            $this->error("Unknown case \"{$case}\".");
            $this->listCases();

            return self::FAILURE;
        }

        if ($case === 'recovery' && $protection === null) {
            $protection = 'on';
        }
        if ($protection !== null) {
            config(['fansapi.queue.protection' => $protection]);
        }

        return match ($case) {
            'reset' => $this->reset($store),
            'recovery' => $this->recovery($store, $bus),
            'replay' => $this->call('incident:replay'),
            'check' => $this->call('fansapi:check-queue'),
            default => $this->scenario(Scenario::from($case), $store, $bus),
        };
    }

    private function status(): int
    {
        $this->line('handler: '.config('fansapi.handler').'  |  protection: '.config('fansapi.queue.protection'));
        $profile = Profile::where('username', IncidentBaseline::USERNAME)->first();
        $this->line($profile
            ? "profile {$profile->username}: likes {$profile->likes}, revision {$profile->revision}"
            : 'profile: not created yet (any case creates it)');
        $this->listCases();

        return self::SUCCESS;
    }

    private function listCases(): void
    {
        $this->line('Cases:');
        foreach (Scenario::cases() as $scenario) {
            $this->line("  {$scenario->value}");
        }
        foreach (self::EXTRA_CASES as $name => $what) {
            $this->line("  {$name}  - {$what}");
        }
    }

    private function reset(ScenarioStore $store): int
    {
        $store->reset();
        $this->callSilent('incident:baseline');
        $this->info('Reset: baseline 120000 likes revision 10, simulator cleared. Handler in use: '.config('fansapi.handler').'.');

        return self::SUCCESS;
    }

    private function scenario(Scenario $scenario, ScenarioStore $store, Dispatcher $bus): int
    {
        $profile = $this->freshBaseline($store, $scenario);
        $runs = $scenario === Scenario::OlderRevision ? 2 : 1;
        $this->headline($scenario->value);

        $seen = [];
        for ($i = 1; $i <= $runs; $i++) {
            $before = $profile->fresh()->only(['likes', 'revision']);
            $started = microtime(true);
            [$status, $attempt] = $this->dispatchAndWait($bus, $profile);
            $after = $profile->fresh();

            $this->newLine();
            $this->line($runs > 1 ? "Refresh {$i} of {$runs}" : 'Refresh');
            $this->line(sprintf('  %-9s %s -> %s', 'likes', $before['likes'], $after->likes));
            $this->line(sprintf('  %-9s %s -> %s', 'revision', $before['revision'], $after->revision));
            $this->line(sprintf('  %-9s %s', 'upstream', $attempt?->http_status ? "HTTP {$attempt->http_status}" : 'no response'));
            $this->line(sprintf('  %-9s %s', 'job', $status));
            $this->line(sprintf('  %-9s %s%s', 'attempt', $attempt?->outcome ?? 'none', $attempt?->decision ? " (decision {$attempt->decision})" : ''));
            $this->line(sprintf('  %-9s %s', 'failure', $after->last_failure_reason ?? '-'));
            $this->line(sprintf('  %-9s %.1f s', 'took', microtime(true) - $started));

            if ($attempt) {
                $seen[$attempt->handler] = true;
            }
            if (($after->likes === 0 && $before['likes'] > 0) || $after->revision < $before['revision']) {
                $this->warn("DAMAGE: the job reports {$status} but the stored data went from {$before['likes']} likes / revision {$before['revision']} to {$after->likes} / {$after->revision}.");
            }
        }

        return $this->verifyHandler($seen);
    }

    private function recovery(ScenarioStore $store, Dispatcher $bus): int
    {
        $profile = $this->freshBaseline($store, Scenario::RateLimited);
        $this->headline('recovery (rate limit, then lifted)');
        if (config('fansapi.queue.protection') !== 'on') {
            $this->warn('Protection is off: a 429 ends the job, so nothing will recover.');
        }

        $started = microtime(true);
        $jobId = (string) $bus->dispatch(new RefreshProfileJob($profile->id));
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline && ! RefreshAttempt::where('profile_id', $profile->id)->where('http_status', 429)->exists()) {
            usleep(250_000);
        }
        $this->line(sprintf('Rate limit seen after %.1f s. Lifting it now.', microtime(true) - $started));
        $store->set($profile->account, Scenario::NewFormat);

        $this->waitForJob($profile, $jobId);
        $after = $profile->fresh();

        $this->table(
            ['#', 'upstream', 'outcome', 'decision', 'delay ms', 'held because'],
            RefreshAttempt::where('profile_id', $profile->id)->orderBy('id')->get()->map(fn ($a, $n) => [
                $n + 1, $a->http_status ?? '-', $a->outcome, $a->decision ?? '-', $a->delay_ms ?? '-', $a->held_reason ?? '-',
            ])->all(),
        );
        $this->line(sprintf('Data: likes %s, revision %s. Total %.1f s.', $after->likes, $after->revision, microtime(true) - $started));

        return $this->verifyHandler(RefreshAttempt::where('profile_id', $profile->id)->pluck('handler')->flip()->all());
    }

    private function freshBaseline(ScenarioStore $store, Scenario $scenario): Profile
    {
        $store->reset();
        $this->callSilent('incident:baseline');
        $profile = Profile::where('username', IncidentBaseline::USERNAME)->sole();
        $store->set($profile->account, $scenario);

        return $profile;
    }

    private function headline(string $case): void
    {
        $this->info("Case: {$case}  |  handler: ".config('fansapi.handler').'  |  protection: '.config('fansapi.queue.protection'));
    }

    /** @return array{0: string, 1: RefreshAttempt|null} [job status, the last attempt row of this refresh] */
    private function dispatchAndWait(Dispatcher $bus, Profile $profile): array
    {
        $after = (int) RefreshAttempt::where('profile_id', $profile->id)->max('id');
        $jobId = (string) $bus->dispatch(new RefreshProfileJob($profile->id));

        return $this->waitForJob($profile, $jobId, $after);
    }

    /**
     * Terminal: the job failed (its failure fields are written before it fails), or its last attempt is neither
     * failed, running nor held. A failed row alone may still be retried.
     *
     * @return array{0: string, 1: RefreshAttempt|null}
     */
    private function waitForJob(Profile $profile, string $jobId, int $afterAttemptId = 0): array
    {
        $deadline = microtime(true) + (int) $this->option('wait');
        do {
            $failed = $jobId !== '' && $jobId !== '0' && DB::table('failed_jobs')->where('uuid', $jobId)->exists();
            $attempt = RefreshAttempt::where('profile_id', $profile->id)->where('id', '>', $afterAttemptId)->orderByDesc('id')->first();
            if ($failed || ($attempt && ! in_array($attempt->outcome, ['failed', 'running', 'held'], true))) {
                return [$failed ? 'failed' : 'completed', $attempt];
            }
            usleep(250_000);
        } while (microtime(true) < $deadline);

        $this->warn('Timed out waiting for the job.');

        return ['timed out', $attempt ?? null];
    }

    /** @param array<string, mixed> $seen handler class names recorded by the worker */
    private function verifyHandler(array $seen): int
    {
        $configured = app(ResponseHandler::class)::class;
        $used = array_keys($seen);
        if ($used !== [] && $used !== [$configured]) {
            $this->warn('WARNING: the worker used '.implode(', ', $used)." but this command expects {$configured}. Run: docker compose exec horizon php artisan horizon:terminate");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
