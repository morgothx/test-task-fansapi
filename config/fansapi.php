<?php

return [
    /*
    | Timeout ordering that the whole incident depends on:
    |   http_timeout (client gives up)  <  slow_delay (fake upstream stalls)  <  job_timeout (worker kills the job)
    | If slow_delay were below http_timeout the "slow" scenario would just succeed; if it were above
    | job_timeout the worker would kill the job before the HTTP client reports a timeout.
    */
    'upstream' => [
        'base_url' => env('FAKE_UPSTREAM_URL', 'http://app:8000'),
        'http_timeout' => (float) env('FANSAPI_HTTP_TIMEOUT', 5),
        'connect_timeout' => (float) env('FANSAPI_CONNECT_TIMEOUT', 2),
    ],

    'fake_upstream' => [
        // Off unless switched on: the production image must not serve a stand-in upstream by accident.
        'enabled' => (bool) env('FANSAPI_FAKE_UPSTREAM', false),
        'slow_delay' => (int) env('FANSAPI_SLOW_DELAY', 12),
        'rate_limit_per_minute' => (int) env('FANSAPI_RATE_LIMIT', 60),
        'default_scenario' => env('FANSAPI_DEFAULT_SCENARIO', 'old_format'),
        // Seconds announced by the rate_limited_retry_after scenario.
        'retry_after_seconds' => (int) env('FANSAPI_RETRY_AFTER_SECONDS', 4),
        // Optional stall (milliseconds) before a rate-limited response, to model an upstream that is slow while it throttles.
        'throttle_delay_ms' => (int) env('FANSAPI_THROTTLE_DELAY_MS', 0),
    ],

    'job_timeout' => (int) env('FANSAPI_JOB_TIMEOUT', 30),

    // Response handler used by the refresh job: "safe" (correct) or "broken" (the incident, kept for the comparison).
    'handler' => env('FANSAPI_HANDLER', 'safe'),

    // Largest upstream body that is ever read (bytes). Over it, the response is invalid.
    'max_response_bytes' => (int) env('FANSAPI_MAX_RESPONSE_BYTES', 262144),

    /*
    | Queue behaviour (spec keep-the-queue-moving). Every value can be set from the environment.
    | The unique-job lock lifetime is NOT a setting: it is derived from these budgets (see RetryBudgets).
    */
    'queue' => [
        // "on" or "off". Read once when a job is dispatched and stored in the job; workers follow the job's mode.
        'protection' => env('FANSAPI_QUEUE_PROTECTION', 'on'),

        // The Nth temporary failure ends the job (so N - 1 retries).
        'temporary_attempts' => (int) env('FANSAPI_QUEUE_TEMPORARY_ATTEMPTS', 4),
        'backoff_base' => (float) env('FANSAPI_QUEUE_BACKOFF_BASE', 2),   // seconds
        'backoff_max' => (float) env('FANSAPI_QUEUE_BACKOFF_MAX', 30),    // seconds

        'rate_limit_releases' => (int) env('FANSAPI_QUEUE_RATE_LIMIT_RELEASES', 6),
        'rate_limit_delay_min' => (float) env('FANSAPI_QUEUE_RATE_LIMIT_DELAY_MIN', 3),
        'rate_limit_delay_max' => (float) env('FANSAPI_QUEUE_RATE_LIMIT_DELAY_MAX', 8),
        'retry_after_cap' => (float) env('FANSAPI_QUEUE_RETRY_AFTER_CAP', 20),   // upper bound for an announced delay
        'cooling_jitter' => (float) env('FANSAPI_QUEUE_COOLING_JITTER', 5),      // spread when jobs come back

        // Simultaneous attempts per account. Must stay below the Horizon worker processes.
        'account_limit' => (int) env('FANSAPI_QUEUE_ACCOUNT_LIMIT', 2),
        'account_limit_delay_min' => (float) env('FANSAPI_QUEUE_ACCOUNT_LIMIT_DELAY_MIN', 1),
        'account_limit_delay_max' => (float) env('FANSAPI_QUEUE_ACCOUNT_LIMIT_DELAY_MAX', 3),
        'profile_busy_delay_min' => (float) env('FANSAPI_QUEUE_PROFILE_BUSY_DELAY_MIN', 2),
        'profile_busy_delay_max' => (float) env('FANSAPI_QUEUE_PROFILE_BUSY_DELAY_MAX', 5),

        // Lifetime of an account slot and of the per-profile run lock: longer than job_timeout, shorter than retry_after.
        'slot_seconds' => (int) env('FANSAPI_QUEUE_SLOT_SECONDS', 60),

        // Allowance, in the pending-time ceiling, for holds and for waiting in the queue before a worker takes the job.
        'pending_margin' => (int) env('FANSAPI_QUEUE_PENDING_MARGIN', 120),
    ],

    'schedule' => [
        'hot_threshold' => 100000, // strictly more than this is "hot"; exactly 100000 is not
        'hot_hours' => 24,
        'cold_hours' => 72,
    ],

    // Public profile fields are stored, capped. Anything else in a response is dropped.
    'details' => [
        'name_max' => 100,
        'about_max' => 500,
    ],
];
