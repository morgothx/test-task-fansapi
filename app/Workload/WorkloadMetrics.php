<?php

namespace App\Workload;

use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Queue\AttemptDecision;
use App\Refresh\RefreshOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Figures of one workload run, read only from the attempt rows that carry the run's identifier and from the
 * profiles of the run. Nothing here comes from job status or from the queue: a completed job proves nothing.
 *
 * Definitions:
 *  - upstream attempt: a row that made (or began) a request. Held rows made none and are counted apart.
 *  - recorded success: a job whose last row says complete with a success outcome (the broken handler records one
 *    for every response, so this can be false); expected-data refresh: a profile that holds the expected data.
 *  - wait: start time minus ready time of an upstream attempt. A job put back for a retry is not waiting during
 *    the delay, so that time is excluded by construction (its next attempt becomes ready when the delay ends).
 *  - damaged profile: stored data that is neither the baseline nor the expected data.
 */
class WorkloadMetrics
{
    private const SUCCESS = [RefreshOutcome::MarkedSuccess->value, RefreshOutcome::Applied->value, RefreshOutcome::Confirmed->value];

    /**
     * @param  array<string, mixed>  $run
     * @return array{accounts: array<string, array<string, mixed>>, total: array<string, mixed>, reconciliation: array<string, array<int, array<string, int>>>}
     */
    public function compute(array $run): array
    {
        $allProfileIds = collect($run['profiles'])->flatten()->all();
        $rows = RefreshAttempt::where('run_id', $run['run_id'])->whereIn('profile_id', $allProfileIds)->orderBy('id')->get();
        $profiles = Profile::whereIn('id', $allProfileIds)->get()->keyBy('id');

        $accounts = [];
        foreach ($run['profiles'] as $account => $ids) {
            $accounts[$account] = $this->figures(
                $run,
                $account,
                $rows->whereIn('profile_id', $ids),
                $profiles->only($ids),
                $run['jobs'][$account] ?? count($ids),
                $run['burst_account'] === $account,
            );
        }

        $total = $this->figures($run, null, $rows, $profiles, array_sum($run['jobs'] ?? []), false);
        $total['recovery_seconds'] = null;

        return ['accounts' => $accounts, 'total' => $total, 'reconciliation' => $this->reconcile($run, $rows)];
    }

    /**
     * The handler and protection mode the worker really used for this run (workers keep the code and settings they
     * started with, so this can differ from what the dispatching process is configured with).
     *
     * @return array{handlers: array<int, string>, protections: array<int, string>}
     */
    public function seen(string $runId): array
    {
        $rows = RefreshAttempt::where('run_id', $runId);

        return [
            'handlers' => (clone $rows)->distinct()->orderBy('handler')->pluck('handler')->all(),
            'protections' => (clone $rows)->whereNotNull('protection')->distinct()->orderBy('protection')->pluck('protection')->all(),
        ];
    }

    /**
     * The ordered rows of one profile in a run, for the report's trail of a throttled profile.
     *
     * @return array<int, array<string, mixed>>
     */
    public function trail(int $profileId, string $runId): array
    {
        return RefreshAttempt::where('run_id', $runId)->where('profile_id', $profileId)->orderBy('id')->get()
            ->map(fn (RefreshAttempt $row) => [
                'delivery' => $row->attempt, 'request' => $row->upstream_attempt, 'outcome' => $row->outcome,
                'http_status' => $row->http_status, 'failure_class' => $row->failure_class, 'reason' => $row->failure_reason,
                'decision' => $row->decision, 'held_reason' => $row->held_reason, 'delay_ms' => $row->delay_ms,
                'ready_at' => $row->ready_at?->format('H:i:s.v'), 'started_at' => $row->started_at?->format('H:i:s.v'),
            ])->all();
    }

    /**
     * @param  Collection<int, RefreshAttempt>  $rows
     * @param  Collection<int, Profile>  $profiles
     * @return array<string, mixed>
     */
    private function figures(array $run, ?string $account, Collection $rows, Collection $profiles, int $jobs, bool $isBurst): array
    {
        $upstream = $rows->whereNotNull('upstream_attempt');
        $terminal = $rows->filter(fn (RefreshAttempt $r) => in_array($r->decision, [AttemptDecision::Complete->value, AttemptDecision::GiveUp->value], true));
        $finishedJobs = $terminal->pluck('job_uuid')->unique();
        $recorded = $terminal->filter(fn (RefreshAttempt $r) => $r->decision === AttemptDecision::Complete->value && in_array($r->outcome, self::SUCCESS, true))->pluck('job_uuid')->unique()->count();
        $expected = $profiles->filter(fn (Profile $p) => $p->likes === $run['expected']['likes'] && $p->revision === $run['expected']['revision'])->count();
        $damaged = $profiles->filter(fn (Profile $p) => ! $this->isData($p, $run['baseline']) && ! $this->isData($p, $run['expected']))->count();
        $waits = $upstream->filter(fn (RefreshAttempt $r) => $r->ready_at && $r->started_at)
            ->map(fn (RefreshAttempt $r) => $r->ready_at->floatDiffInSeconds($r->started_at, false));
        $unfinished = max(0, $jobs - $finishedJobs->count());

        return [
            'jobs' => $jobs,
            'jobs_finished' => $finishedJobs->count(),
            'jobs_unfinished' => $unfinished,
            'upstream_attempts' => $upstream->count(),
            'held_attempts' => $rows->where('outcome', RefreshOutcome::Held->value)->count(),
            'recorded_successes' => $recorded,
            'expected_data_refreshes' => $expected,
            'attempts_per_recorded_success' => $recorded > 0 ? round($upstream->count() / $recorded, 2) : null,
            'attempts_per_expected_refresh' => $expected > 0 ? round($upstream->count() / $expected, 2) : null,
            'wait_max_seconds' => $waits->isEmpty() ? null : round($waits->max(), 2),
            'wait_avg_seconds' => $waits->isEmpty() ? null : round($waits->avg(), 2),
            'worker_busy_seconds' => round($upstream->filter(fn (RefreshAttempt $r) => $r->started_at && $r->finished_at)->sum(fn (RefreshAttempt $r) => $r->started_at->floatDiffInSeconds($r->finished_at, false)), 2),
            'peak_concurrent' => $this->peakConcurrent($upstream),
            'unfinished_oldest_age_seconds' => $this->oldestUnfinished($rows, $finishedJobs, $unfinished, $run),
            'damaged_profiles' => $damaged,
            'drain_seconds' => $this->drain($rows),
            'recovery_seconds' => $isBurst ? $this->recovery($run, $terminal) : null,
            'recovery_breakdown' => $isBurst ? $this->recoveryBreakdown($run, $terminal) : null,
        ];
    }

    private function isData(Profile $profile, array $data): bool
    {
        return $profile->likes === $data['likes'] && $profile->revision === $data['revision'];
    }

    /** @param Collection<int, RefreshAttempt> $upstream */
    private function peakConcurrent(Collection $upstream): int
    {
        $events = [];
        foreach ($upstream as $row) {
            if ($row->started_at === null) {
                continue;
            }
            $events[] = [(float) $row->started_at->format('U.u'), 1];
            $events[] = [(float) ($row->finished_at ?? now())->format('U.u'), -1];
        }
        // At the same instant an end counts before a start: back-to-back attempts are not concurrent.
        usort($events, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $running = $peak = 0;
        foreach ($events as [, $change]) {
            $running += $change;
            $peak = max($peak, $running);
        }

        return $peak;
    }

    /**
     * @param  Collection<int, RefreshAttempt>  $rows
     * @param  Collection<int, string>  $finishedJobs
     */
    private function oldestUnfinished(Collection $rows, Collection $finishedJobs, int $unfinished, array $run): ?float
    {
        if ($unfinished === 0) {
            return null;
        }

        $ages = $rows->groupBy('job_uuid')->reject(fn ($jobRows, $job) => $finishedJobs->contains($job))
            ->map(function (Collection $jobRows): float {
                $last = $jobRows->last();

                return (float) ($last->next_ready_at ?? $last->started_at ?? $last->ready_at)->floatDiffInSeconds(now(), false);
            });

        // Jobs with no row at all were never taken by a worker: they have waited since the run began.
        $untouched = $unfinished - $ages->count();
        if ($untouched > 0 && isset($run['started_at'])) {
            $ages->push((float) Carbon::parse($run['started_at'])->floatDiffInSeconds(now(), false));
        }

        return $ages->isEmpty() ? null : round($ages->max(), 2);
    }

    /** @param Collection<int, RefreshAttempt> $rows */
    private function drain(Collection $rows): ?float
    {
        $end = $rows->pluck('finished_at')->filter()->max();
        $start = $rows->pluck('ready_at')->filter()->min();

        return $end && $start ? round($start->floatDiffInSeconds($end, false), 2) : null;
    }

    /** @param Collection<int, RefreshAttempt> $terminal */
    private function recovery(array $run, Collection $terminal): ?float
    {
        $cleared = isset($run['burst_cleared_at']) ? Carbon::parse($run['burst_cleared_at']) : null;
        $last = $terminal->where('decision', AttemptDecision::Complete->value)->pluck('finished_at')->filter()->max();

        // A run that finished before the limit cleared never needed to recover: no figure, not a negative one.
        return $cleared && $last && $last->gte($cleared) ? round($cleared->floatDiffInSeconds($last, false), 2) : null;
    }

    /**
     * Where the recovery time went, for the last job of the account that succeeded: from the limit clearing until
     * that job was ready again (the cooling or retry delay still running), its wait for a worker, and the attempt itself.
     *
     * @param  Collection<int, RefreshAttempt>  $terminal
     * @return array{cleared_to_ready: float, ready_to_start: float, attempt: float}|null
     */
    private function recoveryBreakdown(array $run, Collection $terminal): ?array
    {
        $cleared = isset($run['burst_cleared_at']) ? Carbon::parse($run['burst_cleared_at']) : null;
        $last = $terminal->where('decision', AttemptDecision::Complete->value)->filter(fn (RefreshAttempt $r) => $r->finished_at)->sortBy('finished_at')->last();

        if (! $cleared || ! $last || $last->finished_at->lt($cleared) || ! $last->ready_at || ! $last->started_at) {
            return null;
        }

        return [
            'cleared_to_ready' => round(max(0.0, $cleared->floatDiffInSeconds($last->ready_at, false)), 2),
            'ready_to_start' => round($last->ready_at->floatDiffInSeconds($last->started_at, false), 2),
            'attempt' => round($last->started_at->floatDiffInSeconds($last->finished_at, false), 2),
        ];
    }

    /**
     * Rows against the upstream's own count, per account and status (0 = the client got no response).
     *
     * @param  Collection<int, RefreshAttempt>  $rows
     * @return array<string, array<int, array<string, int>>>
     */
    private function reconcile(array $run, Collection $rows): array
    {
        $result = [];
        foreach ($run['profiles'] as $account => $ids) {
            $fromRows = $rows->whereIn('profile_id', $ids)->whereNotNull('upstream_attempt')
                ->groupBy(fn (RefreshAttempt $r) => (int) $r->http_status)->map->count();
            $fromUpstream = collect($run['upstream_counts'][$account] ?? []);
            foreach ($fromRows->keys()->merge($fromUpstream->keys())->unique()->sort() as $status) {
                $r = (int) $fromRows->get($status, 0);
                $u = (int) $fromUpstream->get($status, 0);
                $result[$account][(int) $status] = ['rows' => $r, 'upstream' => $u, 'difference' => $r - $u];
            }
        }

        return $result;
    }
}
