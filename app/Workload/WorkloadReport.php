<?php

namespace App\Workload;

/** Renders the data of one workload run as Markdown. Pure: the same data gives the same text. */
class WorkloadReport
{
    /** Label => key of the figure, in the order of the report. */
    public const FIGURES = [
        'Jobs' => 'jobs',
        'Jobs finished' => 'jobs_finished',
        'Unfinished jobs' => 'jobs_unfinished',
        'Upstream attempts' => 'upstream_attempts',
        'Held attempts (no request made)' => 'held_attempts',
        'Recorded successes' => 'recorded_successes',
        'Expected-data refreshes' => 'expected_data_refreshes',
        'Attempts per recorded success' => 'attempts_per_recorded_success',
        'Attempts per expected-data refresh' => 'attempts_per_expected_refresh',
        'Longest wait of an attempt (s)' => 'wait_max_seconds',
        'Average wait of an attempt (s)' => 'wait_avg_seconds',
        'Worker time used by attempts (s)' => 'worker_busy_seconds',
        'Peak concurrent attempts' => 'peak_concurrent',
        'Oldest unfinished job age (s)' => 'unfinished_oldest_age_seconds',
        'Damaged profiles' => 'damaged_profiles',
        'Drain time (s)' => 'drain_seconds',
        'Recovery after the burst cleared (s)' => 'recovery_seconds',
    ];

    /** @param array<string, mixed> $data header, metrics, trail */
    public function markdown(array $data): string
    {
        $header = $data['header'];
        $metrics = $data['metrics'];
        $out = [];

        $out[] = '# Workload report';
        $out[] = '';
        $out[] = '- Date: '.$header['date'];
        $out[] = '- Commit: '.($header['commit'] ?: 'not recorded');
        $out[] = '- Handler seen in the attempts: '.implode(', ', $header['handlers_seen'] ?: ['none']);
        $out[] = '- Queue protection seen in the attempts: '.implode(', ', $header['protections_seen'] ?: ['none']);
        foreach ($header['settings'] as $name => $value) {
            $out[] = "- {$name}: ".(is_array($value) ? json_encode($value) : $value);
        }

        $columns = array_keys($metrics['accounts']);
        $out[] = '';
        $out[] = '## Figures';
        $out[] = '';
        $out[] = '| Figure | '.implode(' | ', $columns).' | Total |';
        $out[] = '|---|'.str_repeat('---|', count($columns) + 1);
        foreach (self::FIGURES as $label => $key) {
            $cells = array_map(fn (string $account) => $this->cell($metrics['accounts'][$account][$key] ?? null, $key), $columns);
            $cells[] = $this->cell($metrics['total'][$key] ?? null, $key);
            $out[] = "| {$label} | ".implode(' | ', $cells).' |';
        }

        $total = $metrics['total'];
        $out[] = '';
        $out[] = '## Reading the waits';
        $out[] = '';
        $out[] = "All jobs are dispatched at the same moment, so every job is ready at time zero and an attempt's wait is the time until a worker is free for it. "
            ."The attempts used {$total['worker_busy_seconds']} s of worker time in total on {$header['settings']['worker_processes']} worker processes, "
            .'so the last job to start waits about that time divided by the processes, plus the time workers spend on jobs of the throttled account (each rate-limited response is delayed by the upstream for the recorded throttle delay).';
        foreach ($metrics['accounts'] as $account => $figures) {
            if (($figures['recovery_breakdown'] ?? null) !== null) {
                $b = $figures['recovery_breakdown'];
                $out[] = '';
                $out[] = "## Where the recovery of {$account} went ({$figures['recovery_seconds']} s from the limit clearing to its last success)";
                $out[] = '';
                $out[] = "- {$b['cleared_to_ready']} s: from the limit clearing until the last job was ready again (the cooling or retry delay of its earlier 429 was still running: announced Retry-After plus the random spread of that release)";
                $out[] = "- {$b['ready_to_start']} s: waiting for a free worker and for the account's attempt slot";
                $out[] = "- {$b['attempt']} s: the attempt that succeeded";
            }
        }

        $out[] = '';
        $out[] = '## Attempt rows against what the upstream says it sent';
        $out[] = '';
        $out[] = 'Status 0 means the client got no response. A difference is shown, not hidden: a request that the upstream counted but the worker never recorded (a killed worker) or the reverse appears here.';
        $out[] = '';
        foreach ($metrics['reconciliation'] as $account => $statuses) {
            foreach ($statuses as $status => $counts) {
                $flag = $counts['difference'] === 0 ? 'ok' : 'DIFFERENCE '.sprintf('%+d', $counts['difference']);
                $out[] = "- {$account} status {$status}: rows {$counts['rows']} | upstream {$counts['upstream']} | {$flag}";
            }
        }

        $out[] = '';
        $out[] = '## Trail of one throttled profile';
        $out[] = '';
        $out[] = '| Delivery | Request | Outcome | HTTP | Decision | Held because | Delay (ms) | Started |';
        $out[] = '|---|---|---|---|---|---|---|---|';
        foreach ($data['trail'] as $step) {
            $out[] = '| '.implode(' | ', array_map(fn ($value) => $value ?? '-', [
                $step['delivery'], $step['request'], $step['outcome'], $step['http_status'], $step['decision'],
                $step['held_reason'], $step['delay_ms'], $step['started_at'],
            ])).' |';
        }

        return implode("\n", $out)."\n";
    }

    private function cell(mixed $value, string $key): string
    {
        if ($value === null) {
            return str_starts_with($key, 'attempts_per') ? 'not computable' : '-';
        }

        return (string) $value;
    }
}
