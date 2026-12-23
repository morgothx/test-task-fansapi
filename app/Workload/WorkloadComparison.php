<?php

namespace App\Workload;

/** Runs side by side, in the order given: the same figures, and what each run really used. */
class WorkloadComparison
{
    private const PER_ACCOUNT = [
        'Upstream attempts' => 'upstream_attempts',
        'Held attempts (no request made)' => 'held_attempts',
        'Recorded successes' => 'recorded_successes',
        'Expected-data refreshes' => 'expected_data_refreshes',
        'Longest wait of an attempt (s)' => 'wait_max_seconds',
        'Worker time used by attempts (s)' => 'worker_busy_seconds',
        'Peak concurrent attempts' => 'peak_concurrent',
        'Damaged profiles' => 'damaged_profiles',
        'Recovery after the burst cleared (s)' => 'recovery_seconds',
    ];

    /** @param array<string, mixed> ...$runs */
    public function markdown(array ...$runs): string
    {
        $labels = array_map(fn (array $run) => $this->label($run), $runs);
        $out = ['# Workload comparison', ''];
        $out[] = $this->row('', $labels);
        $out[] = '|---|'.str_repeat('---|', count($runs));
        $out[] = $this->row('Date', array_map(fn ($r) => $r['header']['date'], $runs));
        $out[] = $this->row('Commit', array_map(fn ($r) => $r['header']['commit'] ?: 'not recorded', $runs));
        $out[] = $this->row('Handler seen in the attempts', array_map(fn ($r) => implode(', ', $r['header']['handlers_seen']), $runs));
        $out[] = $this->row('Queue protection seen in the attempts', array_map(fn ($r) => implode(', ', $r['header']['protections_seen']), $runs));

        $out[] = '';
        $out[] = '## Totals';
        $out[] = '';
        $out[] = $this->row('Figure', $labels);
        $out[] = '|---|'.str_repeat('---|', count($runs));
        foreach (WorkloadReport::FIGURES as $label => $key) {
            $out[] = $this->row($label, array_map(fn ($r) => $this->cell($r['metrics']['total'][$key] ?? null, $key), $runs));
        }

        foreach (array_keys(end($runs)['metrics']['accounts']) as $account) {
            $out[] = '';
            $out[] = "## Account {$account}";
            $out[] = '';
            $out[] = $this->row('Figure', $labels);
            $out[] = '|---|'.str_repeat('---|', count($runs));
            foreach (self::PER_ACCOUNT as $label => $key) {
                $out[] = $this->row($label, array_map(fn ($r) => $this->cell($r['metrics']['accounts'][$account][$key] ?? null, $key), $runs));
            }
        }

        $out[] = '';
        $out[] = '## Requests the upstream actually answered, per account and status';
        $out[] = '';
        foreach ($runs as $i => $run) {
            foreach ($run['metrics']['reconciliation'] as $account => $statuses) {
                $out[] = "- {$labels[$i]}, {$account}: ".implode(', ', array_map(fn ($status, $counts) => "{$status} x{$counts['upstream']}", array_keys($statuses), $statuses));
            }
        }

        return implode("\n", $out)."\n";
    }

    /** @param array<string, mixed> $run */
    private function label(array $run): string
    {
        $handler = preg_replace('/ResponseHandler$/', '', class_basename($run['header']['handlers_seen'][0] ?? 'none'));

        return $handler.' + protection '.($run['header']['protections_seen'][0] ?? 'none');
    }

    /** @param array<int, mixed> $cells */
    private function row(string $first, array $cells): string
    {
        return '| '.$first.' | '.implode(' | ', $cells).' |';
    }

    private function cell(mixed $value, string $key): string
    {
        return $value === null ? (str_starts_with($key, 'attempts_per') ? 'not computable' : '-') : (string) $value;
    }
}
