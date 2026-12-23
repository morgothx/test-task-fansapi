<?php

use App\Models\Profile;
use App\Queue\AttemptRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

it('keeps the microseconds of the ready, start and finish times so that short waits can be measured', function () {
    $profile = Profile::factory()->create();
    Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00.250000'));
    $recorder = app(AttemptRecorder::class);

    $row = $recorder->begin($profile, 'job-1', 1, 'SafeResponseHandler', 'on', null, Carbon::parse('2026-12-23 10:00:00.100000'));
    Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00.750000'));
    $recorder->finish($row, ['outcome' => 'applied', 'decision' => 'complete']);

    $row = $row->fresh();
    expect($row->ready_at->format('H:i:s.u'))->toBe('10:00:00.100000')
        ->and($row->started_at->format('H:i:s.u'))->toBe('10:00:00.250000')
        ->and($row->finished_at->format('H:i:s.u'))->toBe('10:00:00.750000')
        ->and($row->created_at)->not->toBeNull();

    Carbon::setTestNow();
});
