<?php

namespace Tests\Support;

use Illuminate\Queue\Jobs\FakeJob;

/**
 * One delivery of a queued job to a worker, without a queue: a stable job id, a chosen delivery number
 * (the queue's `attempts()`), and the released / failed / deleted flags of Laravel's own FakeJob.
 */
class FakeDelivery extends FakeJob
{
    public ?\Throwable $thrown = null;

    public function __construct(private readonly string $jobId, int $delivery)
    {
        $this->attempts = $delivery;
    }

    public function uuid()
    {
        return $this->jobId;
    }

    public function getJobId()
    {
        return $this->jobId;
    }
}
