<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresFakeUpstream;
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
use Illuminate\Support\Facades\Process;

/**
 * Runs every scenario through the REAL path: Redis queue -> Horizon worker -> real HTTP call to
 * /fake-upstream -> handler -> PostgreSQL, then writes what happened as evidence.
 * Needs the stack running (`make up`). The first request of the slow scenario waits for the HTTP timeout.
 */
#[Signature('incident:reproduce {--wait=60 : Seconds to wait for each job} {--output=docs/evidence/incident-reproduction.md}')]
#[Description('Run all scenarios through the real queue and HTTP path and save the evidence table')]
class IncidentReproduce extends Command
{
    use RequiresFakeUpstream;

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /** @var array<string, true> */
    private array $handlersSeen = [];

    public function handle(ScenarioStore $store, Dispatcher $bus): int
    {
        if ($this->fakeUpstreamIsOff()) {
            return self::FAILURE;
        }

        // The reproduction describes a single attempt per refresh. The protection mode is stored in each job when it is
        // dispatched, so fixing it here (this process dispatches every job) makes the evidence independent of the setting.
        config(['fansapi.queue.protection' => 'off']);

        $configured = app(ResponseHandler::class)::class;
        $this->info("Handler configured in this process: {$configured}");

        foreach (Scenario::cases() as $scenario) {
            $store->reset();
            $this->callSilent('incident:baseline');
            $profile = Profile::where('username', IncidentBaseline::USERNAME)->sole();
            $store->set($profile->account, $scenario);
            $before = $profile->only(['likes', 'revision', 'last_success_at']);

            $runs = $scenario === Scenario::OlderRevision ? 2 : 1;
            $statuses = [];
            $outcomes = [];
            $httpStatuses = [];
            $likes = [$before['likes']];
            $revisions = [$before['revision']];
            for ($i = 1; $i <= $runs; $i++) {
                $this->line("  {$scenario->value}: refresh {$i}/{$runs} ...");
                [$status, $http, $outcome] = $this->runOnce($bus, $profile);
                $statuses[] = $status;
                $outcomes[] = $outcome;
                $httpStatuses[] = $http ?? 'none';
                $profile->refresh();
                $likes[] = $profile->likes;
                $revisions[] = $profile->revision;
            }

            $after = $profile->fresh();
            $this->rows[] = [
                'scenario' => $scenario->value.($runs > 1 ? ' (2 refreshes)' : ''),
                'response' => implode(' then ', $httpStatuses),
                'likes' => implode(' -> ', $likes),
                'revision' => implode(' -> ', $revisions),
                'success_time' => $after->last_success_at?->gt($before['last_success_at']) ? 'advanced' : 'unchanged',
                'job' => implode(' then ', $statuses),
                'outcome' => implode(' then ', $outcomes),
                'failure' => $after->last_failure_reason ?? '-',
            ];
        }

        $store->reset();
        $this->callSilent('incident:baseline');

        $seen = array_keys($this->handlersSeen);
        $mismatch = $seen !== [$configured];
        if ($mismatch) {
            $this->warn('WARNING: the worker used '.implode(', ', $seen ?: ['(no attempts recorded)'])." but this process is configured for {$configured}. Run: docker compose exec horizon php artisan horizon:terminate");
        }

        $markdown = $this->markdown($configured, $seen, $mismatch);
        $path = base_path($this->option('output'));
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $markdown);
        $this->newLine();
        $this->line($markdown);
        $this->info('Saved to '.$this->option('output'));

        return $mismatch ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: string, 1: int|null, 2: string} [job status, http status of the attempt, attempt outcome] */
    private function runOnce(Dispatcher $bus, Profile $profile): array
    {
        $jobId = (string) $bus->dispatch(new RefreshProfileJob($profile->id));
        $deadline = microtime(true) + (int) $this->option('wait');

        while (microtime(true) < $deadline) {
            $failed = DB::table('failed_jobs')->where('uuid', $jobId)->exists();
            $attempt = RefreshAttempt::where('job_uuid', $jobId)->first();

            // Terminal: the job failed (its failure fields are written before it fails), or it finished
            // with a recorded attempt that is not a failure. A failed attempt row alone is not final yet,
            // and a `running` or `held` row means the attempt has not finished (the slow scenario is running).
            if ($failed || ($attempt && ! in_array($attempt->outcome, ['failed', 'running', 'held'], true))) {
                if ($attempt) {
                    $this->handlersSeen[$attempt->handler] = true;
                }

                return [$failed ? 'failed' : 'completed', $attempt?->http_status, $attempt?->outcome ?? 'none'];
            }
            usleep(250_000);
        }

        return ['timed out waiting', null, 'none'];
    }

    /** @param list<string> $seen */
    private function markdown(string $configured, array $seen, bool $mismatch): string
    {
        $commit = trim(Process::path(base_path())->run(['git', '-c', 'safe.directory=*', 'rev-parse', '--short', 'HEAD'])->output()) ?: 'unknown';
        $dirty = trim(Process::path(base_path())->run(['git', '-c', 'safe.directory=*', 'status', '--porcelain'])->output()) !== '';

        $label = str_contains($configured, 'Broken') ? 'broken handler' : 'correct handler';
        $out = "# Incident reproduction ({$label})\n\n";
        $out .= '- Generated (UTC): '.now()->utc()->format('Y-m-d H:i:s')."\n";
        $out .= '- Handler seen in the worker attempt rows: '.implode(', ', array_map(fn ($h) => "`{$h}`", $seen) ?: ['none'])."\n";
        $out .= "- Handler configured for the command: `{$configured}`".($mismatch ? ' **(MISMATCH: worker config is stale)**' : '')."\n";
        $out .= "- Source commit: `{$commit}`".($dirty ? ' + uncommitted changes (dirty)' : '')."\n";
        $out .= sprintf("- Timeouts: HTTP %ss < slow delay %ss < job %ss\n", config('fansapi.upstream.http_timeout'), config('fansapi.fake_upstream.slow_delay'), config('fansapi.job_timeout'));
        $out .= "- Path: Redis queue -> Horizon worker -> real HTTP to /fake-upstream -> handler -> PostgreSQL\n";
        $out .= "- Every scenario starts from the last valid data: 120000 likes, revision 10.\n\n";
        $out .= "| Scenario | Upstream response | Likes | Revision | Last success time | Job | Attempt outcome | Last failure |\n|---|---|---|---|---|---|---|---|\n";
        foreach ($this->rows as $r) {
            $out .= "| {$r['scenario']} | {$r['response']} | {$r['likes']} | {$r['revision']} | {$r['success_time']} | {$r['job']} | {$r['outcome']} | {$r['failure']} |\n";
        }

        return $out."\nA job reported `completed` is not proof that the data is right: see every row where the job completed but likes became 0.\n";
    }
}
