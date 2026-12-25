<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresFakeUpstream;
use App\FakeUpstream\Scenario;
use App\FakeUpstream\ScenarioStore;
use App\Jobs\RefreshProfileJob;
use App\Models\RefreshAttempt;
use App\Queue\QueueTimings;
use App\Refresh\ResponseHandler;
use App\Workload\WorkloadMetrics;
use App\Workload\WorkloadReport;
use App\Workload\WorkloadSetup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * The repeatable workload: two accounts, one of which answers 429 for a while, through the REAL path (Redis queue,
 * Horizon workers, HTTP to the simulated upstream, PostgreSQL). The numbers are small and recorded in the report.
 */
#[Signature('workload:run {--profiles=6 : Profiles per account (one job each)} {--burst=20 : Seconds the burst account stays rate limited} {--wait=240 : Seconds to wait for every job to finish} {--commit= : Commit id to print in the report} {--output=docs/evidence/workload-run : Path without extension for the report (.md) and the data (.json)}')]
#[Description('Run the two-account workload through the real queue and write the report and its data')]
class WorkloadRun extends Command
{
    use RequiresFakeUpstream;

    public function handle(WorkloadSetup $setup, ScenarioStore $upstream, WorkloadMetrics $metrics, WorkloadReport $report, QueueTimings $timings): int
    {
        if ($this->fakeUpstreamIsOff()) {
            return self::FAILURE;
        }

        $pending = Queue::size('default');
        if ($pending > 0) {
            $this->error("The queue still holds {$pending} job(s) (ready, delayed or reserved). A job keeps the mode it was dispatched with and would pollute this run.");
            $this->line('Empty it first:  php artisan queue:clear redis --queue=default');

            return self::FAILURE;
        }

        $configuredHandler = app(ResponseHandler::class)::class;
        $profilesPerAccount = (int) $this->option('profiles');
        $runId = (string) Str::ulid();
        $ids = $setup->prepare($profilesPerAccount);
        $upstream->set(WorkloadSetup::BURST_ACCOUNT, Scenario::RateLimitedRetryAfter);
        $upstream->set(WorkloadSetup::HEALTHY_ACCOUNT, Scenario::NewFormat);

        $started = now();
        $this->info("Run {$runId}: {$profilesPerAccount} profiles on each of acct_burst (429 for {$this->option('burst')} s) and acct_ok.");
        foreach (collect($ids)->flatten() as $id) {
            RefreshProfileJob::dispatch($id, $runId);
        }

        $clearedAt = null;
        $deadline = microtime(true) + (int) $this->option('wait');
        $total = $profilesPerAccount * 2;

        while (microtime(true) < $deadline) {
            if ($clearedAt === null && now()->diffInSeconds($started, true) >= (int) $this->option('burst')) {
                $upstream->set(WorkloadSetup::BURST_ACCOUNT, Scenario::NewFormat);
                $clearedAt = now();
                $this->line('The burst account stopped answering 429.');
            }

            if ($this->finishedJobs($runId) >= $total && $clearedAt !== null) {
                break;
            }
            usleep(500_000);
        }

        $run = [
            'run_id' => $runId,
            'started_at' => $started->toDateTimeString('microsecond'),
            'burst_account' => WorkloadSetup::BURST_ACCOUNT,
            'burst_cleared_at' => $clearedAt?->toDateTimeString('microsecond'),
            'jobs' => array_map('count', $ids),
            'profiles' => $ids,
            'expected' => WorkloadSetup::EXPECTED,
            'baseline' => WorkloadSetup::BASELINE,
            'upstream_counts' => [
                WorkloadSetup::BURST_ACCOUNT => $upstream->responseCounts(WorkloadSetup::BURST_ACCOUNT),
                WorkloadSetup::HEALTHY_ACCOUNT => $upstream->responseCounts(WorkloadSetup::HEALTHY_ACCOUNT),
            ],
        ];
        $computed = $metrics->compute($run);
        $seen = $metrics->seen($runId);
        $values = $timings->values();

        $data = [
            'header' => [
                'date' => now()->format('Y-m-d H:i:s').' UTC',
                'commit' => $this->option('commit'),
                'handlers_seen' => $seen['handlers'],
                'protections_seen' => $seen['protections'],
                'settings' => [
                    'accounts' => 'acct_burst (rate limited), acct_ok (healthy)',
                    'profiles_per_account' => $profilesPerAccount,
                    'burst_seconds' => (int) $this->option('burst'),
                    'upstream_retry_after_seconds' => config('fansapi.fake_upstream.retry_after_seconds'),
                    'upstream_throttle_delay_ms' => config('fansapi.fake_upstream.throttle_delay_ms'),
                    'worker_processes' => $values['worker_processes'],
                    'account_limit' => $values['account_limit'],
                    'http_timeout_s' => $values['http_timeout'],
                    'job_timeout_s' => $values['job_timeout'],
                    'retry_after_s' => $values['retry_after'],
                    'start_state' => 'every profile at 120000 likes, revision 10; expected after a correct refresh: 121000 likes, revision 11',
                ],
            ],
            'metrics' => $computed,
            'trail' => $metrics->trail($ids[WorkloadSetup::BURST_ACCOUNT][0], $runId),
            'run' => $run,
        ];

        $base = base_path($this->option('output'));
        File::ensureDirectoryExists(dirname($base));
        File::put($base.'.md', $report->markdown($data));
        File::put($base.'.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->warnAboutStaleWorkers($configuredHandler, $seen);

        $total = $computed['total'];
        $this->table(['Figure', 'Value'], [
            ['Jobs finished / dispatched', "{$total['jobs_finished']} / {$total['jobs']}"],
            ['Upstream attempts', $total['upstream_attempts']],
            ['Held attempts', $total['held_attempts']],
            ['Recorded successes', $total['recorded_successes']],
            ['Expected-data refreshes', $total['expected_data_refreshes']],
            ['Damaged profiles', $total['damaged_profiles']],
        ]);
        $this->info("Report: {$base}.md");

        return $total['jobs_unfinished'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function finishedJobs(string $runId): int
    {
        return RefreshAttempt::where('run_id', $runId)->whereIn('decision', ['complete', 'give_up'])->distinct('job_uuid')->count('job_uuid');
    }

    /** @param array{handlers: array<int, string>, protections: array<int, string>} $seen */
    private function warnAboutStaleWorkers(string $configuredHandler, array $seen): void
    {
        $handlerMismatch = $seen['handlers'] !== [] && $seen['handlers'] !== [$configuredHandler];
        $modeMismatch = count($seen['protections']) > 1;

        if ($handlerMismatch || $modeMismatch) {
            $this->warn('The workers used a different handler or mode than this process is configured with: workers keep the code and settings they started with.');
            $this->line('Restart them:  docker compose exec horizon php artisan horizon:terminate   and   docker compose restart scheduler');
        }
    }
}
