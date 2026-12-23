<?php

namespace App\Console\Commands;

use App\Queue\QueueTimings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fansapi:check-queue')]
#[Description('Print the queue timeouts and capacity and fail when the timeout order or the process control extension is wrong')]
class CheckQueue extends Command
{
    public function handle(QueueTimings $timings): int
    {
        $values = $timings->values();

        $this->table(['Setting', 'Value'], [
            ['HTTP timeout (s)', $values['http_timeout']],
            ['job timeout (s)', $values['job_timeout']],
            ['supervisor timeout (s)', $values['supervisor_timeout']],
            ['run lock / account slot (s)', $values['slot_seconds']],
            ['retry_after (s)', $values['retry_after']],
            ['per-account limit', $values['account_limit']],
            ['worker processes (smallest environment)', $values['worker_processes']],
            ['longest pending time (s)', $values['max_pending_seconds']],
            ['unique-job lock (s)', $values['unique_lock_seconds']],
            ['pcntl loaded', $values['pcntl_loaded'] ? 'yes' : 'no'],
        ]);

        $violations = $timings->violations();

        if ($violations === []) {
            $this->info('Timeout order holds: HTTP < job < supervisor < retry_after; job < lock and slot < retry_after; account limit < processes.');

            return self::SUCCESS;
        }

        foreach ($violations as $violation) {
            $this->error($violation);
        }

        return self::FAILURE;
    }
}
