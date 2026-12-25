<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefreshAttempt extends Model
{
    public const UPDATED_AT = null;

    /** The columns the application writes. `id` and `created_at` are not mass-assignable. */
    protected $fillable = [
        'profile_id', 'job_uuid', 'attempt', 'upstream_attempt', 'handler', 'protection', 'run_id',
        'outcome', 'failure_reason', 'failure_class', 'decision', 'delay_ms', 'held_reason',
        'incoming_revision', 'stored_revision', 'http_status', 'rate_limit_limit', 'rate_limit_remaining',
        'ready_at', 'started_at', 'finished_at', 'next_ready_at',
    ];

    /**
     * Microseconds are kept on write: waiting time is measured in fractions of a second. Reading `created_at`
     * (a whole-second column) still works because Laravel falls back to parsing when the format does not match.
     */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'ready_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'next_ready_at' => 'datetime',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }
}
